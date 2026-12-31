<?php
/**
 * Logistics -> Settings (#554): Couriers' services, Purposes, States.
 *
 * Built the way every module's settings page is (UI-Style-Guide, "Layout of a settings page";
 * copied from purchase-orders/settings/index.php): the tab bar comes from the manifest
 * (renderSettingsTabBar) with window.switchTab() on the page, each tab is emitted only for
 * someone holding its permission (logistics/settings/manifest.php) and api/logistics/settings.php
 * checks it again. Each tab is a table of records - name first, row actions as icons, order as
 * up and down arrows - and Add / Edit open the shared dialog (.modal). Full width.
 * Drawn and saved by assets/js/logistics-settings.js.
 *
 * Nothing here is deleted: shipments refer to their service, purpose and state, so a record
 * that is no longer wanted is switched off (In use) instead.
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
$C = function (string $k) { return htmlspecialchars(t('common.' . $k)); };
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
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/logistics.css?v=8">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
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
            <div class="section-header">
                <div><h2><?php echo $S('tab_services'); ?></h2><p class="lg-set-intro"><?php echo $S('services_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="lsAddService"><?php echo $C('add'); ?></button>
            </div>
            <table class="lg-set-table">
                <thead><tr><th><?php echo $S('col_courier'); ?></th><th><?php echo $S('col_service'); ?></th><th><?php echo $S('col_tracking'); ?></th>
                    <th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="lsServices"></tbody>
            </table>
            <?php /* Which Supplier types are couriers - the courier list in the dialog is made of these (LogisticsService::courierSuppliers) */ ?>
            <div class="lg-set-types">
                <h3><?php echo $S('courier_types'); ?></h3>
                <p class="lg-set-intro"><?php echo $S('courier_types_intro'); ?></p>
                <div class="lg-set-typelist" id="lsCourierTypes"></div>
            </div>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'purposes')): ?>
        <div <?php echo $panel('purposes'); ?> data-capability="<?php echo capKey(Cap::LOGISTICS_PURPOSES); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_purposes'); ?></h2><p class="lg-set-intro"><?php echo $S('purposes_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="lsAddPurpose"><?php echo $C('add'); ?></button>
            </div>
            <table class="lg-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_direction'); ?></th><th><?php echo $S('col_ack'); ?></th>
                    <th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="lsPurposes"></tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'states')): ?>
        <div <?php echo $panel('states'); ?> data-capability="<?php echo capKey(Cap::LOGISTICS_STATES); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_states'); ?></h2><p class="lg-set-intro"><?php echo $S('states_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="lsAddState"><?php echo $C('add'); ?></button>
            </div>
            <table class="lg-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_meaning'); ?></th><th><?php echo $S('col_asset_status'); ?></th>
                    <th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="lsStates"></tbody>
            </table>
        </div>
        <?php endif; ?>
<?php endif; ?>
    </div>

<?php if ($ready): ?>
    <!-- A courier's service -->
    <div class="modal" id="lsServiceModal" aria-hidden="true">
        <div class="modal-content lg-set-modal">
            <div class="modal-header" id="lsvTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="lsvId">
                <div class="form-group"><label for="lsvSupplier"><?php echo $S('col_courier'); ?></label><select id="lsvSupplier"></select>
                    <p class="lg-set-hint" id="lsvSupplierHint"></p></div>
                <div class="form-group"><label for="lsvName"><?php echo $S('col_service'); ?></label><input type="text" id="lsvName" maxlength="100" placeholder="<?php echo $S('service_ph'); ?>"></div>
                <div class="form-group"><label for="lsvTracking"><?php echo $S('col_tracking'); ?></label><input type="text" id="lsvTracking" maxlength="500" placeholder="<?php echo $S('tracking_ph'); ?>">
                    <p class="lg-set-hint"><?php echo $S('tracking_hint'); ?></p></div>
                <label class="lg-set-check"><input type="checkbox" id="lsvDefault"> <?php echo $S('service_default'); ?></label>
                <label class="lg-set-check"><input type="checkbox" id="lsvActive" checked> <?php echo $S('col_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-lg-close="lsServiceModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="lsvSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- A purpose -->
    <div class="modal" id="lsPurposeModal" aria-hidden="true">
        <div class="modal-content lg-set-modal">
            <div class="modal-header" id="lspTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="lspId">
                <div class="form-group"><label for="lspName"><?php echo $S('col_name'); ?></label><input type="text" id="lspName" maxlength="100" placeholder="<?php echo $S('purpose_ph'); ?>"></div>
                <div class="form-group"><label for="lspDirection"><?php echo $S('col_direction'); ?></label><select id="lspDirection"></select></div>
                <label class="lg-set-check"><input type="checkbox" id="lspAck"> <?php echo $S('col_ack'); ?></label>
                <p class="lg-set-hint"><?php echo $S('ack_hint'); ?></p>
                <label class="lg-set-check"><input type="checkbox" id="lspActive" checked> <?php echo $S('col_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-lg-close="lsPurposeModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="lspSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- A state -->
    <div class="modal" id="lsStateModal" aria-hidden="true">
        <div class="modal-content lg-set-modal">
            <div class="modal-header" id="lssTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="lssId">
                <div class="form-group"><label for="lssName"><?php echo $S('col_name'); ?></label><input type="text" id="lssName" maxlength="60" placeholder="<?php echo $S('state_ph'); ?>"></div>
                <div class="form-group"><label for="lssMeaning"><?php echo $S('col_meaning'); ?></label><select id="lssMeaning"></select>
                    <p class="lg-set-hint"><?php echo $S('meaning_hint'); ?></p></div>
                <div class="form-group"><label for="lssStatus"><?php echo $S('col_asset_status'); ?></label><select id="lssStatus"></select></div>
                <div class="form-group"><label for="lssColour"><?php echo $S('colour'); ?></label><input type="color" id="lssColour" value="#64748b"></div>
                <label class="lg-set-check"><input type="checkbox" id="lssDefault"> <?php echo $S('is_default_state'); ?></label>
                <p class="lg-set-hint"><?php echo $S('default_state_hint'); ?></p>
                <label class="lg-set-check"><input type="checkbox" id="lssActive" checked> <?php echo $S('col_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-lg-close="lsStateModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="lssSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>
    <script src="../../assets/js/logistics-settings.js?v=3"></script>
<?php else: ?>
    <script>
    /** The switcher renderSettingsTabBar()'s buttons call - here only so the tabs work before Database Verification. */
    window.switchTab = function (tab) {
        document.querySelectorAll('.tabs .tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
        document.querySelectorAll('.tab-content').forEach(c => c.classList.toggle('active', c.id === tab + '-tab'));
        history.replaceState(null, '', '?tab=' + tab);
    };
    </script>
<?php endif; ?>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
