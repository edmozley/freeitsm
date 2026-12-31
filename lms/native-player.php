<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * LMS — the player for an authored (native) course.
 *
 * Included by player.php once it knows the course is native; $course, $courseId
 * and $conn are already set up there, and the session/module guard has run.
 *
 * The content itself is fetched by the JS from api/lms/course_content.php rather
 * than rendered here, because that endpoint is the one that never sends the
 * answer key. Rendering the lessons server-side would mean writing a second
 * query, and a second chance to leak it.
 */

// A piece of player.php, never a page of its own. Opened directly it has no
// course, no access check and no I18n - it used to die with a PHP fatal that
// printed file paths. Send a direct visit through the real player, which does
// the sign-in, module and course-access checks; keep the course id if given.
if (!isset($course, $courseId, $conn)) {
    $id = (int)($_GET['course_id'] ?? 0);
    header('Location: ' . ($id > 0 ? 'player.php?course_id=' . $id : './'));
    exit;
}

require_once __DIR__ . '/../includes/base_url.php';   // BASE_URL if config.php lacks it (GH #129)
$current_page = 'lms';
$path_prefix  = '../';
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
    <!-- Mobile layer: linked AFTER this page's own CSS so its @media rules win on ties. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
</head>
<body data-mobile-module="lms">
    <?php include 'includes/header.php'; ?>

    <div class="lms-native">
        <div class="lms-native-bar">
            <span class="course-title"><?php echo htmlspecialchars($course['title']); ?></span>
            <div class="lms-native-bar-right">
                <div class="lms-native-progress" title="">
                    <div class="lms-native-progress-fill" id="progressFill"></div>
                </div>
                <span class="lms-native-step" id="stepLabel"></span>
                <a href="<?php echo htmlspecialchars($backHref ?? './'); ?>" class="btn btn-secondary" style="font-size: var(--font-size-sm, 12px); padding: 5px var(--space-3, 12px);"><?php echo htmlspecialchars($backLabel ?? t('lms.player.back')); ?></a>
            </div>
        </div>

        <div class="lms-native-body">
            <!-- Contents -->
            <nav class="lms-native-toc" id="toc"></nav>

            <!-- The lesson -->
            <main class="lms-native-main">
                <div id="stage" class="lms-native-stage">
                    <p class="lms-empty"><?php echo htmlspecialchars(t('lms.player.loading')); ?></p>
                </div>

                <div class="lms-native-nav" id="navBar" style="display:none;">
                    <button class="btn btn-secondary" id="prevBtn" onclick="LMSPlayer.prev()"><?php echo htmlspecialchars(t('lms.player.prev')); ?></button>
                    <button class="btn btn-primary" id="nextBtn" onclick="LMSPlayer.next()"><?php echo htmlspecialchars(t('lms.player.next')); ?></button>
                </div>
            </main>
        </div>
    </div>

    <script>
        window.API_BASE  = '../api/lms/';
        window.COURSE_ID = <?php echo (int)$courseId; ?>;
    </script>
    <script src="../assets/js/safe-html.js?v=5"></script>
    <script src="../assets/js/lms-native-player.js?v=5"></script>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
