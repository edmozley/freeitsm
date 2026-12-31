<?php
/**
 * Logistics - one shipment (#554): ?id=N to see and change it, ?new=1 to create one.
 * The details on the left (direction, purpose, From / To, courier, tracking, dates), the state,
 * the assets and the history on the right. Drawn by assets/js/logistics.js (LG_PAGE 'view').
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
$id = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'logistics'];
// Recently viewed (entityVisit never throws): only a shipment this analyst may actually see.
if ($id > 0 && $ready && LogisticsService::canSee($conn, (int)$_SESSION['analyst_id'], $id)) {
    require_once '../includes/recent_trail.php';
    entityVisit('shipment', $id, $conn);
}
$L = function (string $k, array $p = []) { return htmlspecialchars(t('logistics.' . $k, $p)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('logistics', $id ? LogisticsService::reference($id) : t('logistics.form.new_title'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/logistics.css?v=8">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.LG_API = '../api/logistics/shipments.php'; window.LG_PAGE = 'view'; window.LG_SHIP = <?php echo $mayShip ? 'true' : 'false'; ?>; window.LG_ID = <?php echo $id; ?>;</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <div class="lg-wrap page-shell-main">
        <a class="lg-back" href="./">&larr; <?php echo $L('view.back'); ?></a>
<?php if (!$ready): ?>
        <div class="lg-empty"><?php echo $L('not_ready'); ?></div>
<?php else: ?>
        <?php /* A new shipment has no side panel (state, assets, history) - its form takes the full width (lg-view-new) */ ?>
        <div class="lg-view<?php echo $id ? '' : ' lg-view-new'; ?>">
            <section class="lg-card lg-card-form">
                <div class="lg-card-head"><h1 id="lgTitle"><?php echo $id ? htmlspecialchars(LogisticsService::reference($id)) : $L('form.new_title'); ?></h1></div>
                <div class="lg-card-body">
                <form id="lgForm" autocomplete="off">
                    <fieldset class="lg-dirs" id="lgDirs">
                        <legend><?php echo $L('form.direction'); ?></legend>
                        <?php foreach (['in', 'out', 'transfer'] as $d): ?>
                        <label class="lg-dir"><input type="radio" name="direction" value="<?php echo $d; ?>"> <strong><?php echo $L('direction.' . $d); ?></strong><span class="lg-dim"><?php echo $L('direction.' . $d . '_hint'); ?></span></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <div class="lg-grid">
                        <div class="form-group"><label for="lgPurpose"><?php echo $L('form.purpose'); ?></label><select id="lgPurpose"></select></div>
                        <div class="form-group"><label for="lgMode"><?php echo $L('form.mode'); ?></label><select id="lgMode">
                            <option value=""><?php echo $L('form.mode_none'); ?></option>
                            <?php foreach (LogisticsService::MODES as $m): ?><option value="<?php echo $m; ?>"><?php echo $L('mode.' . $m); ?></option><?php endforeach; ?>
                        </select></div>
                        <div class="form-group lg-span2 lg-title-group"><label for="lgTitleIn"><?php echo $L('form.title'); ?></label><input type="text" id="lgTitleIn" maxlength="200"><div class="form-hint"><?php echo $L('form.title_hint'); ?></div></div>
                        <?php foreach (['from', 'to'] as $side): ?>
                        <div class="form-group lg-end" data-side="<?php echo $side; ?>">
                            <label for="lg_<?php echo $side; ?>_type"><?php echo $L('form.' . $side); ?></label>
                            <select id="lg_<?php echo $side; ?>_type">
                                <option value=""><?php echo $L('end.none'); ?></option>
                                <option value="location"><?php echo $L('end.location'); ?></option>
                                <option value="person"><?php echo $L('end.person'); ?></option>
                                <option value="address"><?php echo $L('end.address'); ?></option>
                            </select>
                            <select id="lg_<?php echo $side; ?>_location" data-for="location" hidden aria-label="<?php echo $L('form.location'); ?>"></select>
                            <div class="lg-pick" data-for="person" hidden>
                                <input type="text" id="lg_<?php echo $side; ?>_person_q" placeholder="<?php echo $L('form.person_search'); ?>" aria-label="<?php echo $L('form.person'); ?>">
                                <input type="hidden" id="lg_<?php echo $side; ?>_person">
                                <div class="lg-pick-list" id="lg_<?php echo $side; ?>_person_list" hidden></div>
                            </div>
                            <textarea id="lg_<?php echo $side; ?>_address" data-for="address" rows="3" maxlength="1000" hidden aria-label="<?php echo $L('form.address'); ?>"></textarea>
                        </div>
                        <?php endforeach; ?>
                        <div class="form-group"><label for="lgService"><?php echo $L('form.service'); ?></label><select id="lgService"></select></div>
                        <div class="form-group"><label for="lgRef"><?php echo $L('form.tracking_ref'); ?></label><input type="text" id="lgRef" maxlength="100"></div>
                        <?php // The dispatched, delivered and received dates are stamped by the states - a new shipment only asks when it is expected.
                        foreach (['dispatched_date', 'expected_date', 'delivered_date', 'received_date'] as $d): ?>
                        <div class="form-group"<?php echo !$id && $d !== 'expected_date' ? ' hidden' : ''; ?>><label for="lg_<?php echo $d; ?>"><?php echo $L('form.' . $d); ?></label><input type="date" id="lg_<?php echo $d; ?>"></div>
                        <?php endforeach; ?>
                        <div class="form-group lg-span2"><label for="lgNotes"><?php echo $L('form.notes'); ?></label><textarea id="lgNotes" rows="3" maxlength="10000"></textarea></div>
                    </div>
                    <p class="lg-dim" id="lgRule"><?php echo $L('form.receipt_rule'); ?></p>
                    <div class="lg-error" id="lgError" hidden></div>
                    <div class="lg-actions" id="lgFormActions">
                        <button type="submit" class="btn btn-primary" id="lgSave"><?php echo $L('form.save'); ?></button>
                        <a class="btn btn-secondary" href="./"><?php echo $L('form.cancel'); ?></a>
                    </div>
                </form>
                </div>
            </section>
            <aside class="lg-side" id="lgSide" hidden>
                <section class="lg-card" id="lgStateCard"></section>
                <section class="lg-card" id="lgAssetsCard"></section>
                <section class="lg-card" id="lgLinksCard"></section>
                <section class="lg-card" id="lgHistoryCard"></section>
            </aside>
        </div>
<?php endif; ?>
    </div>
<?php if ($ready): ?>
    <script src="../assets/js/logistics.js?v=6"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
