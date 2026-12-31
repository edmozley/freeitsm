<?php
/**
 * Major incidents -> Settings (wiki Major-Incidents-Design, stage 1): Criteria, Roles.
 *
 * Built the way every module's settings page is (UI-Style-Guide, "Layout of a settings page";
 * copied from logistics/settings/index.php, itself from purchase-orders): the tab bar comes from
 * the manifest (renderSettingsTabBar) with window.switchTab() on the page, each tab is emitted
 * only for someone holding its permission (major-incidents/settings/manifest.php) and
 * api/major-incidents/settings.php checks it again. Each tab is a table of records - name first,
 * order as up and down arrows, row actions as icons - and Add / Edit open the shared dialog
 * (.modal). Full width. Drawn and saved by assets/js/major-incidents-settings.js.
 *
 * Nothing here is deleted: a major incident keeps the criteria and roles it was declared with,
 * so one that is no longer wanted is switched off (In use) instead.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/rbac.php';
require_once '../../includes/settings_manifest.php';
require_once '../../includes/services/major_incidents.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('major-incidents');
$conn = connectToDatabase();
$settingsManifest = settingsManifestFor('major-incidents');
$visibleTabs = settingsVisibleTabs($conn, (int)$_SESSION['analyst_id'], $settingsManifest);
if (!$visibleTabs) { header('Location: ../'); exit; }
$activeTabId = settingsFirstTabId($visibleTabs);
if (!empty($_GET['tab']) && settingsTabVisible($visibleTabs, (string)$_GET['tab'])) $activeTabId = (string)$_GET['tab'];
$ready = MajorIncidentsService::ready($conn);
$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'major-incidents'];
$S = function (string $k, array $p = []) { return htmlspecialchars(t('major-incidents.settings.' . $k, $p)); };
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
    <title><?php echo htmlspecialchars(pageTitle('major-incidents', t('major-incidents.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/major-incidents.css?v=8">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
    <link rel="stylesheet" href="../../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>window.MI_SETTINGS_API = '../../api/major-incidents/settings.php';</script>
</head>
<body class="page-shell" data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>
    <div class="page-shell-main container mi-settings">
        <?php renderSettingsTabBar($visibleTabs, $activeTabId); ?>
<?php if (!$ready): ?>
        <div class="mi-empty"><?php echo htmlspecialchars(t('major-incidents.not_ready')); ?></div>
<?php else: ?>
        <?php if (settingsTabVisible($visibleTabs, 'general')): ?>
        <div <?php echo $panel('general'); ?> data-capability="<?php echo capKey(Cap::MAJOR_INCIDENTS_GENERAL); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_general'); ?></h2><p class="mi-set-intro"><?php echo $S('general_intro'); ?></p></div>
            </div>
            <div class="mi-set-form">
                <h3><?php echo $S('children_heading'); ?></h3>
                <div class="form-group">
                    <label for="msChildrenMode"><?php echo $S('children_on_resolve'); ?></label>
                    <select id="msChildrenMode">
                        <?php foreach (['ask', 'always', 'never'] as $m): ?><option value="<?php echo $m; ?>"><?php echo $S('children_' . $m); ?></option><?php endforeach; ?>
                    </select>
                    <p class="mi-set-hint"><?php echo $S('children_on_resolve_hint'); ?></p>
                </div>
                <div class="form-group">
                    <label for="msChildrenStatus"><?php echo $S('children_status'); ?></label>
                    <select id="msChildrenStatus"></select>
                    <p class="mi-set-hint"><?php echo $S('children_status_hint'); ?></p>
                </div>
                <?php /* Stage 3: how often to update, and the stakeholders each new one starts with. */ ?>
                <h3><?php echo $S('comms_heading'); ?></h3>
                <div class="form-group">
                    <label for="msUpdateEvery"><?php echo $S('update_every'); ?></label>
                    <select id="msUpdateEvery">
                        <?php foreach (MajorIncidentsService::CADENCE_CHOICES as $n): ?><option value="<?php echo $n; ?>"><?php echo htmlspecialchars($n > 0 ? t('major-incidents.comms.every_n', ['n' => $n]) : t('major-incidents.comms.every_none')); ?></option><?php endforeach; ?>
                    </select>
                    <p class="mi-set-hint"><?php echo $S('update_every_hint'); ?></p>
                </div>
                <div class="form-group">
                    <label for="msStakeholders"><?php echo $S('stakeholders'); ?></label>
                    <textarea id="msStakeholders" rows="4" maxlength="2000"></textarea>
                    <p class="mi-set-hint"><?php echo $S('stakeholders_hint'); ?></p>
                </div>
                <?php /* Stage 4: whether a review is required, and when it is due. */ ?>
                <h3><?php echo $S('review_heading'); ?></h3>
                <div class="form-group">
                    <label for="msReviewMode"><?php echo $S('review_mode'); ?></label>
                    <select id="msReviewMode">
                        <option value="required"><?php echo $S('review_required'); ?></option>
                        <option value="optional"><?php echo $S('review_optional'); ?></option>
                    </select>
                    <p class="mi-set-hint"><?php echo $S('review_mode_hint'); ?></p>
                </div>
                <div class="form-group">
                    <label for="msReviewDays"><?php echo $S('review_due_days'); ?></label>
                    <input type="number" id="msReviewDays" min="1" max="60" step="1">
                    <p class="mi-set-hint"><?php echo $S('review_due_hint'); ?></p>
                </div>
                <?php /* Stage 6: the signals that suggest a major incident. */ ?>
                <h3><?php echo $S('signals_heading'); ?></h3>
                <p class="mi-set-hint"><?php echo $S('signals_intro'); ?></p>
                <?php $modes = function () use ($S) { $o = ''; foreach (['off', 'suggest', 'declare'] as $m) $o .= '<option value="' . $m . '">' . $S('mode_' . $m) . '</option>'; return $o; }; ?>
                <div class="form-group">
                    <label for="msSigStatus"><?php echo $S('signal_status'); ?></label>
                    <select id="msSigStatus"><?php echo $modes(); ?></select>
                    <p class="mi-set-hint"><?php echo $S('signal_status_hint'); ?></p>
                </div>
                <div class="form-group">
                    <label for="msSigCmdb"><?php echo $S('signal_cmdb'); ?></label>
                    <select id="msSigCmdb"><?php echo $modes(); ?></select>
                    <p class="mi-set-hint"><?php echo $S('signal_cmdb_hint'); ?></p>
                </div>
                <div class="form-group">
                    <label for="msSigCount"><?php echo $S('cmdb_count'); ?></label>
                    <input type="number" id="msSigCount" min="2" max="100" step="1">
                </div>
                <div class="form-group">
                    <label for="msSigMinutes"><?php echo $S('cmdb_minutes'); ?></label>
                    <input type="number" id="msSigMinutes" min="5" max="1440" step="5">
                </div>
                <div class="form-group">
                    <label for="msSigManager"><?php echo $S('signal_manager'); ?></label>
                    <select id="msSigManager"></select>
                    <p class="mi-set-hint"><?php echo $S('signal_manager_hint'); ?></p>
                </div>
                <button type="button" class="btn btn-primary" id="msSaveGeneral"><?php echo $C('save'); ?></button>
                <span class="mi-set-saved" id="msGeneralSaved" hidden><?php echo $S('saved'); ?></span>
            </div>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'criteria')): ?>
        <div <?php echo $panel('criteria'); ?> data-capability="<?php echo capKey(Cap::MAJOR_INCIDENTS_CRITERIA); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_criteria'); ?></h2><p class="mi-set-intro"><?php echo $S('criteria_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="msAddCriterion"><?php echo $C('add'); ?></button>
            </div>
            <table class="mi-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_description'); ?></th>
                    <th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="msCriteria"></tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'playbooks')): ?>
        <div <?php echo $panel('playbooks'); ?> data-capability="<?php echo capKey(Cap::MAJOR_INCIDENTS_PLAYBOOKS); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_playbooks'); ?></h2><p class="mi-set-intro"><?php echo $S('playbooks_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="msAddPlaybook"><?php echo $C('add'); ?></button>
            </div>
            <div id="msPlaybooks"></div>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'review')): ?>
        <div <?php echo $panel('review'); ?> data-capability="<?php echo capKey(Cap::MAJOR_INCIDENTS_REVIEW); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_review'); ?></h2><p class="mi-set-intro"><?php echo $S('review_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="msAddQuestion"><?php echo $C('add'); ?></button>
            </div>
            <table class="mi-set-table">
                <thead><tr><th><?php echo $S('col_question'); ?></th><th><?php echo $S('col_hint'); ?></th>
                    <th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="msQuestions"></tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'roles')): ?>
        <div <?php echo $panel('roles'); ?> data-capability="<?php echo capKey(Cap::MAJOR_INCIDENTS_ROLES); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_roles'); ?></h2><p class="mi-set-intro"><?php echo $S('roles_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="msAddRole"><?php echo $C('add'); ?></button>
            </div>
            <table class="mi-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_description'); ?></th><th><?php echo $S('col_required'); ?></th>
                    <th><?php echo $S('col_reminded'); ?></th><th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="msRoles"></tbody>
            </table>
        </div>
        <?php endif; ?>
<?php endif; ?>
    </div>

<?php if ($ready): ?>
    <!-- Stage 5: a playbook -->
    <div class="modal" id="msPlaybookModal" aria-hidden="true">
        <div class="modal-content mi-set-modal">
            <div class="modal-header" id="mspTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="mspId">
                <div class="form-group"><label for="mspName"><?php echo $S('pb_name'); ?></label><input type="text" id="mspName" maxlength="150" autocomplete="off"></div>
                <div class="form-group"><label for="mspDesc"><?php echo $S('pb_description'); ?></label><textarea id="mspDesc" rows="2" maxlength="1000"></textarea></div>
                <label class="mi-set-check"><input type="checkbox" id="mspDefault"> <?php echo $S('pb_default'); ?></label>
                <label class="mi-set-check"><input type="checkbox" id="mspActive" checked> <?php echo $S('pb_active'); ?></label>
                <p class="mi-set-hint"><?php echo $S('pb_default_hint'); ?></p>
                <h3><?php echo $S('on_declare'); ?></h3>
                <label class="mi-set-check"><input type="checkbox" id="mspChannel"> <?php echo $S('on_channel'); ?></label>
                <label class="mi-set-check"><input type="checkbox" id="mspStatus"> <?php echo $S('on_status'); ?></label>
                <p class="mi-set-hint"><?php echo $S('on_status_hint'); ?></p>
                <div class="form-group"><label for="mspPriority"><?php echo $S('on_priority'); ?></label><select id="mspPriority"></select></div>
                <h3><?php echo $S('overrides'); ?></h3>
                <p class="mi-set-hint"><?php echo $S('overrides_hint'); ?></p>
                <div class="form-group"><label for="mspEvery"><?php echo $S('update_every'); ?></label><select id="mspEvery"></select></div>
                <div class="form-group"><label for="mspChildren"><?php echo $S('children_heading'); ?></label><select id="mspChildren"></select></div>
                <div class="form-group"><label for="mspReview"><?php echo $S('review_heading'); ?></label><select id="mspReview"></select></div>
                <div class="form-group"><label for="mspDays"><?php echo $S('review_due_days'); ?></label><input type="number" id="mspDays" min="1" max="60" step="1"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-mi-close="msPlaybookModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="mspSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- Stage 5: a stage of a playbook -->
    <div class="modal" id="msStageModal" aria-hidden="true">
        <div class="modal-content mi-set-modal">
            <div class="modal-header" id="mstTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="mstId"><input type="hidden" id="mstPlaybook">
                <div class="form-group"><label for="mstName"><?php echo $S('stage_name'); ?></label><input type="text" id="mstName" maxlength="100" autocomplete="off"></div>
                <div class="form-group"><label for="mstDesc"><?php echo $S('stage_description'); ?></label><input type="text" id="mstDesc" maxlength="500" autocomplete="off"></div>
                <div class="form-group"><label for="mstItems"><?php echo $S('stage_items'); ?></label><textarea id="mstItems" rows="6"></textarea>
                    <p class="mi-set-hint"><?php echo $S('stage_items_hint'); ?></p></div>
                <label class="mi-set-check"><input type="checkbox" id="mstActive" checked> <?php echo $S('col_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-mi-close="msStageModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="mstSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- Stage 4: a review question -->
    <div class="modal" id="msQuestionModal" aria-hidden="true">
        <div class="modal-content mi-set-modal">
            <div class="modal-header" id="msqTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="msqId">
                <div class="form-group"><label for="msqQuestion"><?php echo $S('col_question'); ?></label><input type="text" id="msqQuestion" maxlength="300" autocomplete="off" placeholder="<?php echo $S('question_ph'); ?>"></div>
                <div class="form-group"><label for="msqHint"><?php echo $S('col_hint'); ?></label><textarea id="msqHint" rows="3" maxlength="500"></textarea>
                    <p class="mi-set-hint"><?php echo $S('hint_hint'); ?></p></div>
                <label class="mi-set-check"><input type="checkbox" id="msqActive" checked> <?php echo $S('col_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-mi-close="msQuestionModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="msqSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- A criterion -->
    <div class="modal" id="msCriterionModal" aria-hidden="true">
        <div class="modal-content mi-set-modal">
            <div class="modal-header" id="mscTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="mscId">
                <div class="form-group"><label for="mscName"><?php echo $S('col_name'); ?></label><input type="text" id="mscName" maxlength="150" autocomplete="off" placeholder="<?php echo $S('criterion_ph'); ?>"></div>
                <div class="form-group"><label for="mscDesc"><?php echo $S('col_description'); ?></label><textarea id="mscDesc" rows="3" maxlength="500"></textarea>
                    <p class="mi-set-hint"><?php echo $S('criterion_desc_hint'); ?></p></div>
                <label class="mi-set-check"><input type="checkbox" id="mscActive" checked> <?php echo $S('col_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-mi-close="msCriterionModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="mscSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- A role -->
    <div class="modal" id="msRoleModal" aria-hidden="true">
        <div class="modal-content mi-set-modal">
            <div class="modal-header" id="msrTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="msrId">
                <div class="form-group"><label for="msrName"><?php echo $S('col_name'); ?></label><input type="text" id="msrName" maxlength="100" autocomplete="off" placeholder="<?php echo $S('role_ph'); ?>"></div>
                <div class="form-group"><label for="msrDesc"><?php echo $S('col_description'); ?></label><textarea id="msrDesc" rows="3" maxlength="500"></textarea></div>
                <label class="mi-set-check"><input type="checkbox" id="msrRequired"> <?php echo $S('col_required'); ?></label>
                <p class="mi-set-hint"><?php echo $S('required_hint'); ?></p>
                <label class="mi-set-check"><input type="checkbox" id="msrReminded"> <?php echo $S('reminded_label'); ?></label>
                <p class="mi-set-hint"><?php echo $S('reminded_hint'); ?></p>
                <label class="mi-set-check"><input type="checkbox" id="msrActive" checked> <?php echo $S('col_active'); ?></label>
                <p class="mi-set-hint" id="msrManagerHint" hidden><?php echo $S('manager_hint'); ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-mi-close="msRoleModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="msrSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>
    <script src="../../assets/js/major-incidents-settings.js?v=6"></script>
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
