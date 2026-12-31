<?php
/**
 * Access -> Reviews (Access-Module-Design, stage 2), for Access managers.
 *
 *   reviews.php          every review, with progress; Start a review
 *   reviews.php?id=N     one review: its services, reviewers, progress; Reassign; CSV
 *   reviews.php?item=N   one service's review: everyone in it (shared renderer,
 *                        assets/js/access-review-item.js), decidable here only when Access ->
 *                        Settings lets Access managers decide - or for a reviewer's own access
 *
 * Owners review on the portal (Services I own -> Reviews), not here. Drawn by
 * assets/js/access-reviews.js from api/access/reviews.php.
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

$current_page = 'reviews';
$path_prefix = '../';
$translationNamespaces = ['common', 'access'];
$R = fn(string $k, array $p = []) => htmlspecialchars(t('access.reviews.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('access', t('access.nav.reviews'))); ?></title>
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
    <script src="../assets/js/access-review-item.js?v=1"></script>
    <script src="../assets/js/access-reviews.js?v=2"></script>
</head>
<body class="access-page" data-mobile-module="access">
    <?php include 'includes/header.php'; ?>
    <?php /* The action row (UI-Style-Guide section 2): starting a review creates one, so it is New.
             On a review or item view it goes back to the list with ?start=1 (access-reviews.js). */
          require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('access.reviews.heading'), [actionRowNew('', t('access.reviews.start_heading'), false, 'arvStartBtn')]); ?>

    <div class="container access-container">
        <div class="tab-content active" id="access_reviews-page">
            <div class="asv-unavailable" id="arvUnavailable" hidden><?php echo $R('not_ready'); ?></div>

            <!-- Every review -->
            <div id="arvList" hidden>
                <p class="asv-intro"><?php echo $R('intro'); ?></p>

                <div class="acc-start" id="arvStart" hidden>
                    <h3><?php echo $R('start_heading'); ?></h3>
                    <div class="acc-set-row">
                        <label for="arvName" class="acc-set-label"><?php echo $R('name'); ?></label>
                        <input type="text" id="arvName" maxlength="150" class="acc-text" placeholder="<?php echo $R('name_ph'); ?>">
                    </div>
                    <div class="acc-set-row">
                        <span class="acc-set-label"><?php echo $R('which'); ?></span>
                        <label class="acc-check"><input type="radio" name="arvWhich" value="due" checked> <span id="arvDueLabel"></span></label>
                        <label class="acc-check"><input type="radio" name="arvWhich" value="all"> <?php echo $R('which_all'); ?></label>
                        <label class="acc-check"><input type="radio" name="arvWhich" value="chosen"> <?php echo $R('which_chosen'); ?></label>
                        <div class="acc-service-picks" id="arvServices" hidden></div>
                    </div>
                    <div class="acc-set-row">
                        <label for="arvDays" class="acc-set-label"><?php echo $R('days'); ?></label>
                        <input type="number" id="arvDays" min="1" max="365" class="acc-num">
                    </div>
                    <div class="acc-editor-actions">
                        <button type="button" class="btn btn-secondary" id="arvStartCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                        <button type="button" class="btn btn-primary" id="arvStartGo"><?php echo $R('start_go'); ?></button>
                    </div>
                </div>

                <table class="settings-table" id="arvTable">
                    <thead><tr>
                        <th><?php echo $R('c_review'); ?></th><th><?php echo $R('c_started'); ?></th><th><?php echo $R('c_due'); ?></th>
                        <th><?php echo $R('c_progress'); ?></th><th><?php echo $R('c_removed'); ?></th><th><?php echo $R('c_state'); ?></th>
                    </tr></thead>
                    <tbody id="arvRows"></tbody>
                </table>
                <div class="asv-empty" id="arvEmpty" hidden><?php echo $R('empty'); ?></div>
            </div>

            <!-- One review -->
            <div id="arvCampaign" hidden>
                <div class="acc-svc-bar">
                    <a class="acc-back" href="reviews.php">&larr; <?php echo $R('back_all'); ?></a>
                    <a class="btn btn-secondary" id="arvCsv" href="#"><?php echo $R('csv'); ?></a>
                </div>
                <div class="acc-svc-title"><h2 id="arvCampaignName"></h2><span id="arvCampaignState"></span></div>
                <p class="asv-intro" id="arvCampaignMeta"></p>
                <table class="settings-table">
                    <thead><tr>
                        <th><?php echo $R('c_service'); ?></th><th><?php echo $R('c_reviewer'); ?></th><th><?php echo $R('c_progress'); ?></th>
                        <th><?php echo $R('c_state'); ?></th><th></th>
                    </tr></thead>
                    <tbody id="arvItems"></tbody>
                </table>
            </div>

            <!-- One service's review -->
            <div id="arvItem" hidden>
                <div class="acc-svc-bar"><a class="acc-back" id="arvItemBack" href="reviews.php">&larr; <?php echo $R('back_review'); ?></a></div>
                <div id="arvItemBody"></div>
            </div>
        </div>
    </div>

    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
