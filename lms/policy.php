<?php
/**
 * LMS - a policy's page, for managers (Policies-Design, stage 1): everyone it reaches and where
 * they stand for the version in force, the permanent record of every acceptance, Export, and
 * Ask everyone again. The policy's TEXT is edited in Knowledge, not here.
 *
 * Drawn by assets/js/lms-policy.js from api/lms/policy.php (view=report).
 *
 * @wiki Policies-Developer-Guide
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
require_once '../includes/rbac.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('lms');
requireCapability(Cap::LMS_MANAGE);   // who has accepted is a manager's question

$courseId = (int)($_GET['course_id'] ?? 0);
$conn     = connectToDatabase();
$stmt = $conn->prepare("SELECT id, title FROM lms_courses WHERE id = ? AND is_active = 1 AND content_type = 'policy'");
$stmt->execute([$courseId]);
$course = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$course) {
    header('Location: index.php');
    exit;
}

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
    <title><?php echo htmlspecialchars(pageTitle('lms', $course['title'])); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/lms.css?v=13">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
</head>
<body data-mobile-module="lms">
    <?php include 'includes/header.php'; ?>

    <div class="policy-admin">
        <div class="policy-admin-head">
            <div style="flex: 1 1 auto; min-width: 0;">
                <h2 id="policyTitle"><?php echo htmlspecialchars($course['title']); ?></h2>
                <div class="policy-admin-meta" id="policyMeta"></div>
            </div>
            <a class="btn btn-secondary" href="index.php"><?php echo htmlspecialchars(t('common.back')); ?></a>
            <a class="btn btn-secondary" href="player.php?course_id=<?php echo (int)$courseId; ?>"><?php echo htmlspecialchars(t('lms.policy.preview')); ?></a>
            <a class="btn btn-secondary" href="../api/lms/policy.php?course_id=<?php echo (int)$courseId; ?>&amp;view=csv"><?php echo htmlspecialchars(t('lms.policy.export')); ?></a>
            <button class="btn btn-primary" id="policyAgainBtn" hidden onclick="LMSPolicy.askAgain()"><?php echo htmlspecialchars(t('lms.policy.again')); ?></button>
        </div>
        <div id="policyWarn"></div>
        <div class="policy-counts" id="policyCounts"></div>

        <h3><?php echo htmlspecialchars(t('lms.policy.people_heading')); ?></h3>
        <p class="policy-admin-meta"><?php echo htmlspecialchars(t('lms.policy.people_intro')); ?></p>
        <table class="lms-table">
            <thead><tr>
                <th><?php echo htmlspecialchars(t('lms.policy.col_person')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_kind')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_state')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_version')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_accepted')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_deadline')); ?></th>
            </tr></thead>
            <tbody id="policyPeople"><tr><td colspan="6" class="lms-empty"><?php echo htmlspecialchars(t('lms.player.loading')); ?></td></tr></tbody>
        </table>

        <h3 style="margin-top: 28px;"><?php echo htmlspecialchars(t('lms.policy.record_heading')); ?></h3>
        <p class="policy-admin-meta"><?php echo htmlspecialchars(t('lms.policy.record_intro')); ?></p>
        <table class="lms-table">
            <thead><tr>
                <th><?php echo htmlspecialchars(t('lms.policy.col_person')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_version')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_accepted')); ?></th>
                <th><?php echo htmlspecialchars(t('lms.policy.col_address')); ?></th>
            </tr></thead>
            <tbody id="policyHistory"></tbody>
        </table>
    </div>

    <script>
        window.API_BASE  = '../api/lms/';
        window.COURSE_ID = <?php echo (int)$courseId; ?>;
        window.KB_BASE   = '../knowledge/';
    </script>
    <script src="../assets/js/lms-policy.js?v=2"></script>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
