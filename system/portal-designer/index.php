<?php
/**
 * System -> Portal home page: the portal designer (stage 2 - wiki
 * Portal-Designer-Design, GH #604).
 *
 * Arrange the self-service portal's home page: sections with a column layout,
 * widgets dragged into the columns, each widget's own heading and options, a look
 * (Classic or Cards), and - on a multi-company install - a design per company.
 * Classic and Cards are the templates to start from; with nothing saved the portal
 * shows the template System -> Self-service portal -> Appearance names.
 *
 * Its own page rather than a tab on System -> Self-service portal: that page is one
 * long form of settings, and a drag-and-drop canvas needs the whole width.
 *
 * Every rule about what a design may hold is in includes/portal_designer.php and is
 * checked again on save (api/system/portal_design.php); this page only edits.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
I18n::initFromSession();
$current_page = 'portal-designer';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
// self-service: the preview draws each block with the portal's own words.
$translationNamespaces = ['common', 'system', 'self-service'];
requireModuleAccess('system');
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.portal_designer.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=34">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/portal-designer.css?v=7">
    <link rel="stylesheet" href="../../assets/css/news-portal.css?v=1">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="system" data-mobile-page="portal-designer">
    <?php include '../includes/header.php'; ?>
    <div class="pdz-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.portal_designer.heading')); ?></h1>
            <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.portal_designer.intro')); ?></p>
        </div></div>

        <div class="pdz-bar" id="pdzBar">
            <label class="pdz-field" id="pdzCompanyField" hidden>
                <span><?php echo htmlspecialchars(t('system.portal_designer.company')); ?></span>
                <select id="pdzCompany"></select>
            </label>
            <label class="pdz-field">
                <span><?php echo htmlspecialchars(t('system.portal_designer.look')); ?></span>
                <select id="pdzLook"></select>
            </label>
            <label class="pdz-field">
                <span><?php echo htmlspecialchars(t('system.portal_designer.start_from')); ?></span>
                <span class="pdz-inline">
                    <select id="pdzTemplate"></select>
                    <button type="button" class="pdz-btn" id="pdzUseTemplate"><?php echo htmlspecialchars(t('system.portal_designer.use')); ?></button>
                </span>
            </label>
            <span class="pdz-spacer"></span>
            <button type="button" class="pdz-btn" id="pdzRemove" hidden><?php echo htmlspecialchars(t('system.portal_designer.remove')); ?></button>
            <button type="button" class="pdz-btn pdz-primary" id="pdzSave"><?php echo htmlspecialchars(t('system.portal_designer.save')); ?></button>
        </div>
        <div class="pdz-status" id="pdzStatus" role="status"></div>
        <div class="pdz-errors" id="pdzErrors" role="alert" hidden></div>

        <div class="pdz-main">
            <div class="pdz-work">
                <div class="pdz-views" role="tablist">
                    <button type="button" class="pdz-view active" data-view="arrange" role="tab" aria-selected="true"><?php echo htmlspecialchars(t('system.portal_designer.view_arrange')); ?></button>
                    <button type="button" class="pdz-view" data-view="preview" role="tab" aria-selected="false"><?php echo htmlspecialchars(t('system.portal_designer.view_preview')); ?></button>
                    <span class="pdz-spacer"></span>
                    <span class="pdz-devices" id="pdzDevices" hidden>
                        <button type="button" class="pdz-view active" data-device="desktop"><?php echo htmlspecialchars(t('system.portal_designer.desktop')); ?></button>
                        <button type="button" class="pdz-view" data-device="phone"><?php echo htmlspecialchars(t('system.portal_designer.phone')); ?></button>
                        <?php /* GH #645: the preview in light or dark, without changing your own theme */ ?>
                        <span class="pdz-sep" aria-hidden="true"></span>
                        <button type="button" class="pdz-view" data-ptheme="light" title="<?php echo htmlspecialchars(t('system.portal_designer.preview_theme_title')); ?>"><?php echo htmlspecialchars(t('system.portal_designer.preview_light')); ?></button>
                        <button type="button" class="pdz-view" data-ptheme="dark" title="<?php echo htmlspecialchars(t('system.portal_designer.preview_theme_title')); ?>"><?php echo htmlspecialchars(t('system.portal_designer.preview_dark')); ?></button>
                    </span>
                </div>
                <div class="pdz-canvas" id="pdzCanvas">
                    <div class="pdz-loading"><?php echo htmlspecialchars(t('system.portal_designer.loading')); ?></div>
                </div>
                <div class="pdz-preview" id="pdzPreview" hidden>
                    <p class="pdz-preview-note"><?php echo htmlspecialchars(t('system.portal_designer.preview_note')); ?></p>
                    <div class="pdz-frame-wrap"><iframe id="pdzFrame" title="<?php echo htmlspecialchars(t('system.portal_designer.view_preview')); ?>"></iframe></div>
                </div>
            </div>
            <aside class="pdz-tray">
                <div class="pdz-side-tabs" role="tablist">
                    <button type="button" class="pdz-view active" data-side="blocks" role="tab" aria-selected="true"><?php echo htmlspecialchars(t('system.portal_designer.tray_heading')); ?></button>
                    <button type="button" class="pdz-view" data-side="style" role="tab" aria-selected="false"><?php echo htmlspecialchars(t('system.portal_designer.style_heading')); ?></button>
                    <button type="button" class="pdz-view" data-side="menu" role="tab" aria-selected="false"><?php echo htmlspecialchars(t('system.portal_designer.menu_heading')); ?></button>
                </div>
                <div id="pdzSideBlocks">
                    <p><?php echo htmlspecialchars(t('system.portal_designer.tray_desc')); ?></p>
                    <div class="pdz-tray-list" id="pdzTray"></div>
                </div>
                <div id="pdzSideMenu" hidden>
                    <p><?php echo htmlspecialchars(t('system.portal_designer.menu_desc')); ?></p>
                    <div id="pdzMenu"></div>
                </div>
                <div id="pdzSideStyle" hidden>
                    <p><?php echo htmlspecialchars(t('system.portal_designer.style_desc')); ?></p>
                    <div id="pdzStyle"></div>
                </div>
            </aside>
        </div>
    </div>
    <script src="../../assets/js/toast.js"></script>
    <script src="../../assets/js/portal-designer.js?v=14"></script>
    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
