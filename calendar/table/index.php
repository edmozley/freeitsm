<?php
/**
 * Calendar Module — Full-screen table view
 *
 * Thin page over the shared data-table engine (assets/js/data-table.js +
 * assets/css/data-table.css). The calendar-specific bits — columns, inline-edit
 * save, event loading — live in assets/js/calendar-table.js.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

requireModuleAccess('calendar');

$current_page = 'table';
$path_prefix = '../../';
$translationNamespaces = ['common', 'calendar'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('calendar', t('calendar.nav.table'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/calendar-grid.css?v=1">
    <link rel="stylesheet" href="../../assets/css/itsm_calendar.css?v=11">
    <link rel="stylesheet" href="../../assets/css/data-table.css?v=7">
    <style>body { --accent: var(--cal-accent, #ef6c00); --accent-hover: var(--cal-accent-hover, #e65100); }</style>
    <!-- Mobile: the shared shell plus LAYER 15c, which already contains a
         .dt-page table view (columns are user-chosen, so it scrolls). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
</head>
<body>
    <?php include '../includes/header.php'; ?>
    <?php /* New in the table view opens the calendar's event form (?new=1) - #185. */
          require_once __DIR__ . '/../../includes/action_row.php';
          renderActionRow(t('calendar.title'), [actionRowNew('../?new=1', t('calendar.sidebar.new_event'), true)], ['accent' => 'cal']); ?>

    <div class="dt-page">
        <?php include '../../includes/data-table-skeleton.php'; ?>
    </div>

    <script src="../../assets/js/data-table.js?v=11"></script>
    <script src="../../assets/js/calendar-table.js?v=3"></script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
