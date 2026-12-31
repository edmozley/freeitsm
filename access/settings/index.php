<?php
/**
 * Access -> Settings (Access-Module-Design): tabs Reviews (stage 2), Privileged access (stage 3),
 * Limited time (stage 4) and History (every change, from the audit trail). Reviews: when reviews start,
 * who reviews, what a decision may do, and the reminders. Every choice was a setting by
 * decision (section 8a of the design); the defaults are today's sensible ones and nothing
 * starts by itself until "Start reviews by themselves" is ticked.
 *
 * Drawn by assets/js/access-settings.js from api/access/settings.php. Gates: the Access
 * module, then Cap::ACCESS_SERVICES.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/rbac.php';
require_once '../../includes/settings_manifest.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('access');
requireCapability(Cap::ACCESS_SERVICES, connectToDatabase());

// The tabs come from the manifest, as on every module's settings page.
$settingsManifest = settingsManifestFor('access');
$visibleTabs = settingsVisibleTabs(connectToDatabase(), (int)$_SESSION['analyst_id'], $settingsManifest);
$activeTabId = 'reviews';
if (!empty($_GET['tab']) && $_GET['tab'] !== 'services' && settingsTabVisible($visibleTabs, (string)$_GET['tab'])) $activeTabId = (string)$_GET['tab'];

$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'access'];
$S = fn(string $k, array $p = []) => htmlspecialchars(t('access.settings.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('access', t('access.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/forms-access-services.css?v=4">
    <link rel="stylesheet" href="../../assets/css/access.css?v=18">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>window.ACCESS_ROOT = '../../';</script>
    <script src="../../assets/js/access-settings.js?v=5"></script>
</head>
<body class="access-page" data-mobile-module="access">
    <?php include '../includes/header.php'; ?>

    <div class="container access-container">
        <div class="acc-settings-page"><?php /* TRAP: a plain wrapper, never a .tab-content - "One page" draws a heading per .tab-content, and this one made "Reviews" appear twice. */ ?>
            <div class="section-header"><h2><?php echo htmlspecialchars(t('access.nav.settings')); ?></h2></div>
            <div class="asv-unavailable" id="arsUnavailable" hidden><?php echo $S('not_ready'); ?></div>

            <div id="arsBody" hidden>
                <?php /* Tabs, like every module's settings (the shared bar from the manifest). The manifest's
                         'services' entry is the module's main page, not a settings tab - left out here. */
                renderSettingsTabBar(array_values(array_filter($visibleTabs, fn($t) => $t['id'] !== 'services')), $activeTabId); ?>
                <div class="tab-content<?php echo $activeTabId === 'reviews' ? ' active' : ''; ?>" id="reviews-tab">
                <p class="asv-intro"><?php echo $S('intro'); ?></p>
                <div class="acc-preview" id="arsPreview"></div>

                <h3 class="acc-set-h"><?php echo $S('sec_start'); ?></h3>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsEnabled"> <strong><?php echo $S('enabled'); ?></strong></label>
                    <small><?php echo $S('enabled_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <span class="acc-set-label"><?php echo $S('schedule'); ?></span>
                    <label class="acc-check"><input type="radio" name="arsMode" value="service"> <?php echo $S('schedule_service'); ?></label>
                    <label class="acc-check"><input type="radio" name="arsMode" value="all"> <?php echo $S('schedule_all'); ?>
                        <input type="number" id="arsAllMonths" min="1" max="36" class="acc-num"> <?php echo $S('months'); ?></label>
                    <small><?php echo $S('schedule_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label for="arsDays" class="acc-set-label"><?php echo $S('days'); ?></label>
                    <input type="number" id="arsDays" min="1" max="365" class="acc-num">
                    <small><?php echo $S('days_help'); ?></small>
                </div>

                <h3 class="acc-set-h"><?php echo $S('sec_reviewers'); ?></h3>
                <div class="acc-set-row">
                    <span class="acc-set-label"><?php echo $S('rules'); ?></span>
                    <ol class="acc-rules" id="arsRules"></ol>
                    <small><?php echo $S('rules_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <span class="acc-set-label"><?php echo $S('fallback'); ?></span>
                    <div id="arsFallback"></div>
                    <small><?php echo $S('fallback_help'); ?></small>
                </div>

                <h3 class="acc-set-h"><?php echo $S('sec_deciding'); ?></h3>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsKeepAll"> <strong><?php echo $S('keep_all'); ?></strong></label>
                    <small><?php echo $S('keep_all_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsReasonKeep"> <strong><?php echo $S('reason_keep'); ?></strong></label>
                    <small><?php echo $S('reason_keep_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label for="arsRemoval" class="acc-set-label"><?php echo $S('removal'); ?></label>
                    <select id="arsRemoval">
                        <option value="direct"><?php echo $S('removal_direct'); ?></option>
                        <option value="giveup"><?php echo $S('removal_giveup'); ?></option>
                    </select>
                    <small><?php echo $S('removal_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsAnalysts"> <strong><?php echo $S('analysts_decide'); ?></strong></label>
                    <small><?php echo $S('analysts_decide_help'); ?></small>
                </div>

                <h3 class="acc-set-h"><?php echo $S('sec_reminders'); ?></h3>
                <div class="acc-set-row">
                    <label for="arsRemind" class="acc-set-label"><?php echo $S('remind_before'); ?></label>
                    <input type="number" id="arsRemind" min="0" max="60" class="acc-num">
                    <small><?php echo $S('remind_before_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label for="arsChase" class="acc-set-label"><?php echo $S('chase_every'); ?></label>
                    <input type="number" id="arsChase" min="0" max="60" class="acc-num">
                    <small><?php echo $S('chase_every_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsManager"> <strong><?php echo $S('manager'); ?></strong></label>
                    <div class="acc-inline"><?php echo $S('manager_days'); ?> <input type="number" id="arsManagerDays" min="1" max="365" class="acc-num"></div>
                    <small><?php echo $S('manager_help'); ?></small>
                </div>

                <div class="acc-editor-actions">
                    <button type="button" class="btn btn-primary" data-ars-save="1"><?php echo $S('save'); ?></button>
                </div>
                </div>

                <div class="tab-content<?php echo $activeTabId === 'privileged' ? ' active' : ''; ?>" id="privileged-tab">
                <?php /* Stage 3: sensitivity - a high-sensitivity service is privileged access. */ ?>
                <h3 class="acc-set-h"><?php echo $S('sec_privileged'); ?></h3>
                <div class="acc-set-row">
                    <label for="arsNewSens" class="acc-set-label"><?php echo $S('new_sensitivity'); ?></label>
                    <select id="arsNewSens">
                        <?php foreach (['low', 'medium', 'high'] as $sv): ?>
                        <option value="<?php echo $sv; ?>"><?php echo htmlspecialchars(t('access.service.sensitivity_' . $sv)); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small><?php echo $S('new_sensitivity_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsHighReason"> <strong><?php echo $S('high_reason_keep'); ?></strong></label>
                    <small><?php echo $S('high_reason_keep_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsHighNoKeepAll"> <strong><?php echo $S('high_no_keep_all'); ?></strong></label>
                    <small><?php echo $S('high_no_keep_all_help'); ?></small>
                </div>

                <div class="acc-editor-actions">
                    <button type="button" class="btn btn-primary" data-ars-save="1"><?php echo $S('save'); ?></button>
                </div>
                </div>

                <div class="tab-content<?php echo $activeTabId === 'expiry' ? ' active' : ''; ?>" id="expiry-tab">
                <?php /* Stage 4: access for a limited time. */ ?>
                <h3 class="acc-set-h"><?php echo $S('sec_expiry'); ?></h3>
                <div class="acc-set-row">
                    <label for="arsExpiryRemind" class="acc-set-label"><?php echo $S('expiry_remind'); ?></label>
                    <input type="number" id="arsExpiryRemind" min="0" max="90" class="acc-num">
                    <small><?php echo $S('expiry_remind_help'); ?></small>
                </div>
                <div class="acc-set-row">
                    <label class="acc-check"><input type="checkbox" id="arsExpiryPerson"> <strong><?php echo $S('expiry_person'); ?></strong></label>
                    <small><?php echo $S('expiry_person_help'); ?></small>
                </div>

                <div class="acc-editor-actions">
                    <button type="button" class="btn btn-primary" data-ars-save="1"><?php echo $S('save'); ?></button>
                </div>
                </div>

                <div class="tab-content<?php echo $activeTabId === 'history' ? ' active' : ''; ?>" id="history-tab">
                <?php /* Every change to these settings, from the Access audit trail (access_audit, service_id NULL). */ ?>
                <h3 class="acc-set-h"><?php echo $S('sec_history'); ?></h3>
                <p class="asv-small"><?php echo $S('history_help'); ?></p>
                <div id="arsHistory"></div>
                </div>

            </div>
        </div>
    </div>

    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
