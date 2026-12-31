<?php
/**
 * News - write or change a story (wiki News-Design, mock-up 3): the blocks on the left, the
 * story in the middle (edited where it sits, drawn by assets/js/news-story.js - the same code
 * the portal uses), and its publishing settings on the right: topic, who sees it, when it goes
 * live and comes down, pinned, read confirmation, and who has read it.
 *
 *   edit.php?id=N           an existing story
 *   edit.php?template=N     a new story from a template (template=0: a blank one)
 *
 * Anyone with the module can open a story they may see; changing it is the service's decision
 * (NewsService::canEdit - Write for drafts, Publish once it is published). Driven by
 * assets/js/news-editor.js through api/news/stories.php and api/news/image.php.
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
$id = (int)($_GET['id'] ?? 0);
$template = isset($_GET['template']) ? (int)$_GET['template'] : null;
if ($ready && !$id && !NewsService::canWrite($conn, (int)$_SESSION['analyst_id'])) { header('Location: ./'); exit; }
// Recently viewed (entityVisit never throws): only a story this analyst may actually see.
if ($ready && $id > 0 && NewsService::canSee($conn, (int)$_SESSION['analyst_id'], $id)) {
    require_once '../includes/recent_trail.php';
    entityVisit('news_story', $id, $conn);
}

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'news'];
$L = function (string $k, array $p = []) { return htmlspecialchars(t('news.' . $k, $p)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('news', t('news.editor.untitled'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=35">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/news.css?v=3">
    <link rel="stylesheet" href="../assets/css/news-story.css?v=1">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.NW_API = '../api/news/stories.php'; window.NW_IMAGE = '../api/news/image.php';
            window.NW_ID = <?php echo $id; ?>; window.NW_TEMPLATE = <?php echo json_encode($template); ?>;</script>
</head>
<body class="page-shell" data-mobile-module="news">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('news.editor.untitled'), [], ['title_id' => 'nwCrumb', 'accent' => 'news',
              'extra' => '<a href="./" class="action-row-btn">' . htmlspecialchars(t('news.editor.back')) . '</a>']); ?>
    <div class="nw-wrap page-shell-main">
<?php if (!$ready): ?>
        <div class="nw-empty"><?php echo $L('not_ready'); ?></div>
<?php else: ?>
        <div id="nwBanner" class="nw-banner" hidden></div>
        <div class="nw-editor">
            <div class="nw-palette-col">
                <div class="nw-panel">
                    <h3><?php echo $L('editor.blocks'); ?></h3>
                    <div class="nw-palette" id="nwPalette"></div>
                    <p class="nw-dim"><?php echo $L('editor.blocks_hint'); ?></p>
                </div>
            </div>
            <div class="nw-panel nw-canvas" id="nwCanvas"></div>
            <div class="nw-panel">
                <h3><?php echo $L('editor.publishing'); ?></h3>
                <div class="nw-pub" id="nwPub">
                    <div class="nw-actions">
                        <button type="button" class="btn btn-secondary" id="nwPreview"><?php echo $L('editor.preview'); ?></button>
                        <button type="button" class="btn btn-secondary" id="nwSave"><?php echo $L('editor.save'); ?></button>
                        <button type="button" class="btn btn-primary" id="nwPublish"><?php echo $L('editor.publish'); ?></button>
                        <button type="button" class="btn btn-secondary" id="nwWithdraw" hidden><?php echo $L('editor.withdraw'); ?></button>
                    </div>
                    <div><label class="nw-lbl" for="nwTopicPick"><?php echo $L('editor.topic'); ?></label><select id="nwTopicPick"></select></div>
                    <div>
                        <span class="nw-lbl"><?php echo $L('editor.who'); ?></span>
                        <label class="nw-check" id="nwEveryoneRow"><input type="checkbox" id="nwEveryone"><span><strong><?php echo $L('editor.everyone'); ?></strong><span class="nw-hint"><?php echo $L('editor.everyone_hint'); ?></span></span></label>
                        <div id="nwAudience">
                            <div id="nwCompaniesWrap"><span class="nw-lbl"><?php echo $L('editor.companies'); ?></span><div class="nw-list-box" id="nwCompanies"></div><p class="nw-hint" id="nwLimitedHint" hidden><?php echo $L('editor.limited_hint'); ?></p></div>
                            <div><span class="nw-lbl"><?php echo $L('editor.groups'); ?></span><div class="nw-list-box" id="nwGroups"></div><p class="nw-hint"><?php echo $L('editor.groups_hint'); ?></p></div>
                        </div>
                        <p class="nw-hint nw-reach" id="nwReach" hidden></p>
                    </div>
                    <div>
                        <label class="nw-lbl" for="nwLiveMode"><?php echo $L('editor.goes_live'); ?></label>
                        <select id="nwLiveMode"><option value="now"><?php echo $L('editor.now'); ?></option><option value="at"><?php echo $L('editor.at'); ?></option></select>
                        <input type="datetime-local" id="nwLiveAt" hidden>
                    </div>
                    <div>
                        <label class="nw-lbl" for="nwDownMode"><?php echo $L('editor.comes_down'); ?></label>
                        <select id="nwDownMode"><option value="never"><?php echo $L('editor.never'); ?></option><option value="at"><?php echo $L('editor.at'); ?></option></select>
                        <input type="datetime-local" id="nwDownAt" hidden>
                        <p class="nw-hint"><?php echo $L('editor.default_days'); ?></p>
                    </div>
                    <label class="nw-check"><input type="checkbox" id="nwPinned"><span><strong><?php echo $L('editor.pin'); ?></strong><span class="nw-hint"><?php echo $L('editor.pin_hint'); ?></span></span></label>
                    <label class="nw-check"><input type="checkbox" id="nwConfirm"><span><strong><?php echo $L('editor.confirm'); ?></strong><span class="nw-hint"><?php echo $L('editor.confirm_hint'); ?></span></span></label>
                    <div id="nwConfirmByRow" hidden><label class="nw-lbl" for="nwConfirmBy"><?php echo $L('editor.confirm_by'); ?></label><input type="date" id="nwConfirmBy"></div>
                    <div class="nw-readers" id="nwReaders" hidden></div>
                    <div class="nw-actions">
                        <button type="button" class="btn btn-secondary" id="nwAsTemplate" hidden><?php echo $L('editor.as_template'); ?></button>
                        <button type="button" class="btn btn-danger" id="nwDelete" hidden><?php echo $L('editor.delete'); ?></button>
                    </div>
                </div>
            </div>
        </div>
        <input type="file" id="nwFile" accept="image/png,image/jpeg,image/gif,image/webp" hidden>
<?php endif; ?>
    </div>
<?php if ($ready): ?>
    <div class="modal" id="nwPreviewModal" aria-hidden="true">
        <div class="modal-content nw-preview-modal">
            <div class="modal-header"><?php echo $L('editor.preview'); ?></div>
            <div class="modal-body"><div id="nwPreviewBody"></div></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-nw-close="nwPreviewModal"><?php echo htmlspecialchars(t('common.close')); ?></button></div>
        </div>
    </div>
    <div class="modal" id="nwTemplateModal" aria-hidden="true">
        <div class="modal-content nw-set-modal">
            <div class="modal-header"><?php echo $L('editor.as_template'); ?></div>
            <div class="modal-body">
                <div class="form-group"><label for="nwTplName"><?php echo $L('editor.template_name'); ?></label><input type="text" id="nwTplName" maxlength="100" autocomplete="off"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-nw-close="nwTemplateModal"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="nwTplSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>
    <script src="../assets/js/news-story.js?v=1"></script>
    <script src="../assets/js/news-editor.js?v=1"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
