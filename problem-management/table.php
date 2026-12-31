<?php
/**
 * Problem Management - full-screen table view (GH #514).
 *
 * Thin page over the shared data-table engine (assets/js/data-table.js +
 * assets/css/data-table.css), like Change Management's table: columns, filters,
 * saved views (table_key 'problems') and CSV export. Priority and assignee edit
 * inline through api/problem-management/update_field.php; status and the long
 * texts stay in the problem's own form (click a row to open it).
 * The problem-specific columns live in assets/js/problem-table.js.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}
requireModuleAccess('problems');

$current_page = 'table';
$path_prefix = '../';
$translationNamespaces = ['common', 'problem-management'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('problems', t('problem-management.nav.table'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/data-table.css?v=7">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=216">
    <style>
        /* The module red for the shared parts (buttons, focus rings), as on the list page. */
        body { --accent: var(--pm-accent, #dc2626); --accent-hover: var(--pm-accent-hover, #b91c1c); --on-accent: var(--pm-on-accent, #fff); }
    </style>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
</head>
<body>
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('common.modules.problems.name_short'),
              [actionRowNew(BASE_URL . 'problem-management/?new=1', t('problem-management.editor.new'), true)],
              ['accent' => 'pm']); ?>

    <div class="dt-page">
        <?php include '../includes/data-table-skeleton.php'; ?>
    </div>

    <script src="../assets/js/data-table.js?v=11"></script>
    <script src="../assets/js/problem-table.js?v=1"></script>
    <script src="../assets/js/mobile.js?v=100"></script>
</body>
</html>
