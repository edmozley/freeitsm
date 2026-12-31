<?php
/**
 * LMS - Learning Management System
 * Dashboard with course management, learning groups, assignments, and progress tracking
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

requireModuleAccess('lms');

// This is the management dashboard. A learner (module access but not lms.manage)
// has no business here — send them to their own courses. Managers and admins
// stay. This is what makes the waffle "LMS" link land everyone in the right place.
if (!analystHasCapability(connectToDatabase(), (int)$_SESSION['analyst_id'], Cap::LMS_MANAGE)) {
    header('Location: my-courses.php');
    exit;
}

// Uploading a SCORM package is its own permission (its code runs as FreeITSM for
// everyone who opens the course - includes/lms_content.php), so the Upload button
// is only there for someone who holds it.
$lmsCanUpload = analystHasCapability(connectToDatabase(), (int)$_SESSION['analyst_id'], Cap::LMS_SCORM_UPLOAD);

$current_page = 'lms';
$path_prefix = '../';
$translationNamespaces = ['common', 'lms'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('lms')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/lms.css?v=13">
    <!-- Mobile layer: linked AFTER this page's own CSS so its @media rules win on ties. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
</head>
<body data-mobile-module="lms">
    <?php include 'includes/header.php'; ?>
    <?php /* The action row (#185). Each tab creates something different, so the
             row shows what the active tab can do (lms.js syncActionRow): Upload
             and New on Courses, New on Groups, Assign on Assignments - Assign is
             not "creating a record", so it keeps its own word. */
          require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('lms.title'), array_values(array_filter([
              $lmsCanUpload ? ['label' => t('lms.courses.upload'), 'onclick' => 'LMS.openUploadModal()', 'id' => 'lmsUploadBtn'] : null,
              actionRowNew('LMS.newForTab()', t('lms.courses.new_tip'), false, 'lmsNewBtn'),
              ['label' => t('lms.assignments.assign'), 'onclick' => 'LMS.openAssignModal()', 'primary' => true, 'id' => 'lmsAssignBtn', 'hidden' => true],
          ])), ['accent' => 'lms']); ?>

    <div class="lms-container">
        <!-- Tabs -->
        <div class="lms-tabs">
            <button class="lms-tab active" data-tab="courses" onclick="LMS.switchTab('courses')"><?php echo htmlspecialchars(t('lms.tabs.courses')); ?></button>
            <button class="lms-tab" data-tab="groups" onclick="LMS.switchTab('groups')"><?php echo htmlspecialchars(t('lms.tabs.groups')); ?></button>
            <button class="lms-tab" data-tab="assignments" onclick="LMS.switchTab('assignments')"><?php echo htmlspecialchars(t('lms.tabs.assignments')); ?></button>
            <button class="lms-tab" data-tab="progress" onclick="LMS.switchTab('progress')"><?php echo htmlspecialchars(t('lms.tabs.progress')); ?></button>
        </div>

        <!-- Courses Tab -->
        <div class="lms-panel" id="panel-courses">
            <div class="lms-panel-header">
                <h2><?php echo htmlspecialchars(t('lms.courses.heading')); ?></h2>
            </div>
            <table class="lms-table">
                <thead>
                    <tr>
                        <th><?php echo htmlspecialchars(t('lms.courses.col_title')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.courses.col_version')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.courses.col_uploaded')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.courses.col_status')); ?></th>
                        <th style="width: 100px;"><?php echo htmlspecialchars(t('lms.courses.col_actions')); ?></th>
                    </tr>
                </thead>
                <tbody id="coursesBody">
                    <tr><td colspan="5" class="lms-empty"><?php echo htmlspecialchars(t('lms.courses.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>

        <!-- Groups Tab -->
        <div class="lms-panel" id="panel-groups" style="display:none;">
            <div class="lms-panel-header">
                <h2><?php echo htmlspecialchars(t('lms.groups.heading')); ?></h2>
            </div>
            <table class="lms-table">
                <thead>
                    <tr>
                        <th><?php echo htmlspecialchars(t('lms.groups.col_name')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.groups.col_description')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.groups.col_members')); ?></th>
                        <th style="width: 100px;"><?php echo htmlspecialchars(t('lms.groups.col_actions')); ?></th>
                    </tr>
                </thead>
                <tbody id="groupsBody">
                    <tr><td colspan="4" class="lms-empty"><?php echo htmlspecialchars(t('lms.groups.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>

        <!-- Assignments Tab -->
        <div class="lms-panel" id="panel-assignments" style="display:none;">
            <div class="lms-panel-header">
                <h2><?php echo htmlspecialchars(t('lms.assignments.heading')); ?></h2>
            </div>
            <table class="lms-table">
                <thead>
                    <tr>
                        <th><?php echo htmlspecialchars(t('lms.assignments.col_course')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.assignments.col_group')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.assignments.col_deadline')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.assignments.col_assigned_by')); ?></th>
                        <th style="width: 100px;"><?php echo htmlspecialchars(t('lms.assignments.col_actions')); ?></th>
                    </tr>
                </thead>
                <tbody id="assignmentsBody">
                    <tr><td colspan="5" class="lms-empty"><?php echo htmlspecialchars(t('lms.assignments.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>

        <!-- Progress Tab -->
        <div class="lms-panel" id="panel-progress" style="display:none;">
            <div class="lms-panel-header">
                <h2><?php echo htmlspecialchars(t('lms.progress.heading')); ?></h2>
                <div class="lms-filters">
                    <select id="filterCourse" onchange="LMS.loadProgress()">
                        <option value=""><?php echo htmlspecialchars(t('lms.progress.all_courses')); ?></option>
                    </select>
                    <select id="filterGroup" onchange="LMS.loadProgress()">
                        <option value=""><?php echo htmlspecialchars(t('lms.progress.all_groups')); ?></option>
                    </select>
                    <select id="filterAnalyst" onchange="LMS.loadProgress()">
                        <option value=""><?php echo htmlspecialchars(t('lms.progress.all_analysts')); ?></option>
                    </select>
                    <select id="filterStatus" onchange="LMS.loadProgress()">
                        <option value=""><?php echo htmlspecialchars(t('lms.progress.all_statuses')); ?></option>
                        <option value="not_started"><?php echo htmlspecialchars(t('lms.status.not_started')); ?></option>
                        <option value="incomplete"><?php echo htmlspecialchars(t('lms.status.incomplete')); ?></option>
                        <option value="completed"><?php echo htmlspecialchars(t('lms.status.completed')); ?></option>
                        <option value="passed"><?php echo htmlspecialchars(t('lms.status.passed')); ?></option>
                        <option value="failed"><?php echo htmlspecialchars(t('lms.status.failed')); ?></option>
                        <option value="overdue"><?php echo htmlspecialchars(t('lms.status.overdue')); ?></option>
                    </select>
                </div>
            </div>
            <table class="lms-table">
                <thead>
                    <tr>
                        <th><?php echo htmlspecialchars(t('lms.progress.col_analyst')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.progress.col_course')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.progress.col_group')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.progress.col_status')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.progress.col_score')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.progress.col_deadline')); ?></th>
                        <th><?php echo htmlspecialchars(t('lms.progress.col_last_access')); ?></th>
                        <th style="width: 60px;"></th>
                    </tr>
                </thead>
                <tbody id="progressBody">
                    <tr><td colspan="8" class="lms-empty"><?php echo htmlspecialchars(t('lms.progress.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>

    </div>

    <!-- Create an authored course -->
    <div class="modal" id="createModal">
        <div class="modal-content" style="max-width: 520px;">
            <div class="modal-header"><?php echo htmlspecialchars(t('lms.create_modal.title')); ?></div>
            <form id="createForm" style="padding: var(--space-5, 20px) var(--space-6, 24px);">
                <!-- A course you write, or a POLICY: a Knowledge article people accept (Policies-Design). -->
                <div class="form-group">
                    <label for="newCourseKind"><?php echo htmlspecialchars(t('lms.create_modal.field_kind')); ?></label>
                    <select id="newCourseKind" onchange="LMS.kindChanged()">
                        <option value="course"><?php echo htmlspecialchars(t('lms.create_modal.kind_course')); ?></option>
                        <option value="policy"><?php echo htmlspecialchars(t('lms.create_modal.kind_policy')); ?></option>
                    </select>
                </div>
                <div class="form-group" id="newPolicyArticleRow" hidden>
                    <label for="newPolicyArticle"><?php echo htmlspecialchars(t('lms.create_modal.field_article')); ?> *</label>
                    <select id="newPolicyArticle" data-searchable></select>
                    <small style="color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('lms.create_modal.article_hint')); ?></small>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.create_modal.field_title')); ?> <span id="newCourseTitleStar">*</span></label>
                    <input type="text" id="newCourseTitle" required>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.create_modal.field_description')); ?></label>
                    <textarea id="newCourseDescription" rows="3"></textarea>
                </div>
                <div class="form-group" id="newCoursePassMarkRow">
                    <label><?php echo htmlspecialchars(t('lms.create_modal.field_pass_mark')); ?></label>
                    <input type="number" id="newCoursePassMark" min="0" max="100" placeholder="<?php echo htmlspecialchars(t('lms.create_modal.pass_mark_placeholder')); ?>">
                    <small style="color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('lms.create_modal.pass_mark_hint')); ?></small>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="LMS.closeModal('createModal')"><?php echo htmlspecialchars(t('lms.create_modal.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('lms.create_modal.create')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Upload Course Modal -->
    <div class="modal" id="uploadModal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="modal-header"><?php echo htmlspecialchars(t('lms.upload_modal.title')); ?></div>
            <form id="uploadForm" enctype="multipart/form-data" style="padding: var(--space-5, 20px) var(--space-6, 24px);">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.upload_modal.field_title')); ?></label>
                    <input type="text" id="courseTitle" required>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.upload_modal.field_description')); ?></label>
                    <textarea id="courseDescription" rows="3"></textarea>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.upload_modal.field_package')); ?></label>
                    <input type="file" id="courseFile" accept=".zip" required>
                    <small style="color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('lms.upload_modal.package_hint')); ?></small>
                    <small style="display:block; margin-top:6px; color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('lms.upload_modal.trust_hint')); ?></small>
                </div>
                <div id="uploadProgress" style="display:none; margin-bottom: var(--space-3, 12px);">
                    <div style="background: var(--border, #e0e0e0); border-radius: var(--radius-sm, 4px); overflow: hidden;">
                        <div id="uploadBar" style="height: 6px; background: var(--lms-accent, #2563eb); width: 0%; transition: width 0.3s;"></div>
                    </div>
                    <small id="uploadStatus" style="color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('lms.upload_modal.uploading')); ?></small>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="LMS.closeModal('uploadModal')"><?php echo htmlspecialchars(t('lms.upload_modal.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary" id="uploadBtn"><?php echo htmlspecialchars(t('lms.upload_modal.submit')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Group Modal -->
    <div class="modal" id="groupModal">
        <div class="modal-content" style="max-width: 600px;">
            <div class="modal-header" id="groupModalTitle"><?php echo htmlspecialchars(t('lms.group_modal.title_new')); ?></div>
            <form id="groupForm" style="padding: var(--space-5, 20px) var(--space-6, 24px);">
                <input type="hidden" id="groupId">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.group_modal.field_name')); ?></label>
                    <input type="text" id="groupName" required>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.group_modal.field_description')); ?></label>
                    <input type="text" id="groupDescription">
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.group_modal.field_members')); ?></label>
                    <div id="membersList" style="max-height: 200px; overflow-y: auto; border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px); padding: var(--space-2, 8px);"></div>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="LMS.closeModal('groupModal')"><?php echo htmlspecialchars(t('lms.group_modal.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('lms.group_modal.save')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Assign Course Modal -->
    <div class="modal" id="assignModal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="modal-header" id="assignModalTitle"><?php echo htmlspecialchars(t('lms.assign_modal.title')); ?></div>
            <form id="assignForm" style="padding: var(--space-5, 20px) var(--space-6, 24px);">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.assign_modal.field_course')); ?></label>
                    <select id="assignCourse" required></select>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.assign_modal.field_group')); ?></label>
                    <select id="assignGroup" required onchange="LMS.assignTargetChanged()"></select>
                </div>

                <?php /* Revealed only when "one person" is chosen. A search rather
                         than a dropdown: an install has thousands of portal users
                         and a <select> of them is unusable. */ ?>
                <div class="form-group" id="assignPersonGroup" style="display: none; position: relative;">
                    <label for="assignPersonSearch"><?php echo htmlspecialchars(t('lms.assign_modal.field_person')); ?></label>
                    <input type="text" id="assignPersonSearch" autocomplete="off"
                           placeholder="<?php echo htmlspecialchars(t('lms.assign_modal.person_placeholder')); ?>"
                           oninput="LMS.searchAssignPeople()">
                    <div id="assignPersonResults" class="lms-person-results"></div>
                    <small id="assignPersonChosen" style="display:none; color: var(--text-muted, #666);"></small>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('lms.assign_modal.field_deadline')); ?></label>
                    <input type="date" id="assignDeadline">
                    <small style="color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('lms.assign_modal.deadline_hint')); ?></small>
                </div>
                <!-- Policies-Design stage 2: somebody reached LATER - joined the group, moved into the
                     department - gets this many days from then, not a deadline that has passed. -->
                <div class="form-group">
                    <label for="assignJoinerDays"><?php echo htmlspecialchars(t('lms.assign_modal.field_joiner_days')); ?></label>
                    <input type="number" id="assignJoinerDays" min="1" max="365" style="width: 110px;">
                    <small style="color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('lms.assign_modal.joiner_days_hint')); ?></small>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="LMS.closeModal('assignModal')"><?php echo htmlspecialchars(t('lms.assign_modal.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('lms.assign_modal.submit')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Learner Data Modal -->
    <div class="modal" id="learnerDataModal">
        <div class="modal-content" style="max-width: 800px; max-height: 90vh;">
            <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center;">
                <span id="learnerDataTitle"><?php echo htmlspecialchars(t('lms.learner_modal.title')); ?></span>
                <button style="background:none;border:none;font-size:var(--font-size-4xl, 24px);cursor:pointer;color:var(--text-faint, #999);" onclick="LMS.closeModal('learnerDataModal')">&times;</button>
            </div>
            <div id="learnerDataBody" style="padding: var(--space-5, 20px) var(--space-6, 24px); overflow-y: auto; flex: 1;"></div>
        </div>
    </div>

    <!-- Toast -->
    <script>window.API_BASE = '../api/lms/';</script>
    <script src="../assets/js/lms.js?v=14"></script>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
