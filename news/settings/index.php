<?php
/**
 * News -> Settings (wiki News-Design, stage 1): General, Topics, Templates.
 *
 * Built the way every module's settings page is (UI-Style-Guide, "Layout of a settings page";
 * copied from major-incidents/settings/index.php): the tab bar comes from the manifest
 * (renderSettingsTabBar) with window.switchTab() on the page, each tab is emitted only for
 * someone holding its permission (news/settings/manifest.php) and api/news/settings.php checks
 * it again. Each list tab is a table - name first, order as up and down arrows, row actions as
 * icons - and Add / Edit open the shared dialog (.modal). Full width. Drawn and saved by
 * assets/js/news-settings.js.
 *
 * Nothing here is deleted: stories keep the topic and template they were made with, so one that
 * is no longer wanted is switched off (In use) instead.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/rbac.php';
require_once '../../includes/settings_manifest.php';
require_once '../../includes/services/news.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('news');
$conn = connectToDatabase();
$settingsManifest = settingsManifestFor('news');
$visibleTabs = settingsVisibleTabs($conn, (int)$_SESSION['analyst_id'], $settingsManifest);
if (!$visibleTabs) { header('Location: ../'); exit; }
$activeTabId = settingsFirstTabId($visibleTabs);
if (!empty($_GET['tab']) && settingsTabVisible($visibleTabs, (string)$_GET['tab'])) $activeTabId = (string)$_GET['tab'];
$ready = NewsService::ready($conn);
$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'news'];
$S = function (string $k, array $p = []) { return htmlspecialchars(t('news.settings.' . $k, $p)); };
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
    <title><?php echo htmlspecialchars(pageTitle('news', t('news.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=35">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/news.css?v=3">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
    <link rel="stylesheet" href="../../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>window.NW_SETTINGS_API = '../../api/news/settings.php'; window.NW_RSS_PATH = '../../self-service/news-rss.php';</script>
</head>
<body class="page-shell" data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>
    <div class="page-shell-main container nw-settings">
        <?php renderSettingsTabBar($visibleTabs, $activeTabId); ?>
<?php if (!$ready): ?>
        <div class="nw-empty"><?php echo htmlspecialchars(t('news.not_ready')); ?></div>
<?php else: ?>
        <?php if (settingsTabVisible($visibleTabs, 'general')): ?>
        <div <?php echo $panel('general'); ?> data-capability="<?php echo capKey(Cap::NEWS_GENERAL); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_general'); ?></h2><p class="nw-set-intro"><?php echo $S('general_intro'); ?></p></div>
            </div>
            <?php /* The house settings rows (purchase-orders/settings): label and help on the left, the control on the right, full width. */ ?>
            <div class="set-row">
                <div><label class="lbl" for="nsExpire"><?php echo $S('expire_default'); ?></label><div class="desc"><?php echo $S('expire_hint'); ?></div></div>
                <div><select id="nsExpire">
                    <?php foreach ([0, 7, 14, 30, 60, 90, 180, 365] as $d): ?><option value="<?php echo $d; ?>"><?php echo $d ? $S('expire_days', ['n' => $d]) : $S('expire_never'); ?></option><?php endforeach; ?>
                </select></div>
            </div>
            <div class="set-row">
                <div><label class="lbl" for="nsConfirmDefault"><?php echo $S('confirm_default'); ?></label><div class="desc"><?php echo $S('confirm_default_hint'); ?></div></div>
                <div><label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="nsConfirmDefault"><span class="toggle-slider"></span></span></label></div>
            </div>
            <div class="set-row">
                <div><label class="lbl" for="nsConfirmDays"><?php echo $S('confirm_days'); ?></label><div class="desc"><?php echo $S('confirm_days_hint'); ?></div></div>
                <div><select id="nsConfirmDays">
                    <?php foreach ([3, 7, 14, 21, 30] as $d): ?><option value="<?php echo $d; ?>"><?php echo $S('expire_days', ['n' => $d]); ?></option><?php endforeach; ?>
                </select></div>
            </div>
            <div class="set-row">
                <div><label class="lbl" for="nsRss"><?php echo $S('rss_label'); ?></label><div class="desc"><?php echo $S('rss_hint'); ?></div></div>
                <div>
                    <label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="nsRss"><span class="toggle-slider"></span></span></label>
                    <div class="nw-set-feed" id="nsRssRow" hidden>
                        <input type="text" id="nsRssUrl" readonly aria-label="<?php echo $S('rss_address'); ?>">
                        <button type="button" class="btn btn-secondary" id="nsRssCopy"><?php echo $S('rss_copy'); ?></button>
                        <button type="button" class="btn btn-secondary" id="nsRssNew"><?php echo $S('rss_change'); ?></button>
                    </div>
                    <div class="dflt" id="nsRssSaveFirst" hidden><?php echo $S('rss_save_first'); ?></div>
                </div>
            </div>
            <div class="set-actions">
                <button type="button" class="btn btn-primary" id="nsSaveGeneral"><?php echo $C('save'); ?></button>
                <span class="nw-set-saved" id="nsGeneralSaved" hidden><?php echo $S('saved'); ?></span>
            </div>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'topics')): ?>
        <div <?php echo $panel('topics'); ?> data-capability="<?php echo capKey(Cap::NEWS_TOPICS); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_topics'); ?></h2><p class="nw-set-intro"><?php echo $S('topics_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="nsAddTopic"><?php echo $C('add'); ?></button>
            </div>
            <table class="nw-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_colour'); ?></th><th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="nsTopics"></tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'templates')): ?>
        <div <?php echo $panel('templates'); ?> data-capability="<?php echo capKey(Cap::NEWS_TEMPLATES); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_templates'); ?></h2><p class="nw-set-intro"><?php echo $S('templates_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="nsAddTemplate"><?php echo $C('add'); ?></button>
            </div>
            <table class="nw-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_blocks'); ?></th><th><?php echo $S('col_options'); ?></th><th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="nsTemplates"></tbody>
            </table>
        </div>
        <?php endif; ?>
<?php endif; ?>
    </div>

<?php if ($ready): ?>
    <div class="modal" id="nsTopicModal" aria-hidden="true">
        <div class="modal-content nw-set-modal">
            <div class="modal-header" id="nstTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="nstId">
                <div class="form-group"><label for="nstName"><?php echo $S('col_name'); ?></label><input type="text" id="nstName" maxlength="60" autocomplete="off" placeholder="<?php echo $S('topic_ph'); ?>"></div>
                <div class="form-group"><label for="nstColour"><?php echo $S('col_colour'); ?></label><input type="color" id="nstColour" value="#2563eb"></div>
                <label class="nw-set-check"><input type="checkbox" id="nstActive" checked> <?php echo $S('col_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-nw-close="nsTopicModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="nstSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>
    <div class="modal" id="nsTemplateModal" aria-hidden="true">
        <div class="modal-content nw-set-modal">
            <div class="modal-header" id="nspTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="nspId">
                <div class="form-group"><label for="nspName"><?php echo $S('col_name'); ?></label><input type="text" id="nspName" maxlength="100" autocomplete="off"></div>
                <div class="form-group"><label for="nspDesc"><?php echo $S('col_description'); ?></label><textarea id="nspDesc" rows="2" maxlength="300"></textarea></div>
                <label class="nw-set-check"><input type="checkbox" id="nspPinned"> <?php echo $S('opt_pinned'); ?></label>
                <label class="nw-set-check"><input type="checkbox" id="nspConfirm"> <?php echo $S('opt_confirm'); ?></label>
                <label class="nw-set-check"><input type="checkbox" id="nspExpire"> <?php echo $S('opt_expire'); ?></label>
                <label class="nw-set-check"><input type="checkbox" id="nspActive" checked> <?php echo $S('col_active'); ?></label>
                <p class="nw-set-hint"><?php echo $S('active_hint'); ?></p>
                <p class="nw-set-hint" id="nspNewHint"><?php echo $S('template_blocks_hint'); ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-nw-close="nsTemplateModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="nspSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>
    <script src="../../assets/js/news-settings.js?v=2"></script>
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
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
