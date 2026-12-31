<?php
/**
 * Major incidents - the list (wiki Major-Incidents-Design, stage 1). Active ones first, then the
 * rest newest first; only those whose ticket this analyst can see (MajorIncidentsService::listFor).
 * Declare opens view.php?new=1 for someone allowed to declare. Drawn by
 * assets/js/major-incidents.js (MI_PAGE 'list') from api/major-incidents/incidents.php.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/rbac.php';
require_once '../includes/services/major_incidents.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('major-incidents');
$conn = connectToDatabase();
$ready = MajorIncidentsService::ready($conn);
$mayDeclare = $ready && MajorIncidentsService::canDeclare($conn, (int)$_SESSION['analyst_id']);

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'major-incidents'];
$L = function (string $k, array $p = []) { return htmlspecialchars(t('major-incidents.' . $k, $p)); };
$status = in_array($_GET['status'] ?? '', ['active', 'resolved', 'stood_down', 'closed', 'review_open', 'review_overdue'], true) ? $_GET['status'] : '';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('major-incidents')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/major-incidents.css?v=10">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=216">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.MI_API = '../api/major-incidents/incidents.php'; window.MI_PAGE = 'list'; window.MI_BASE = <?php echo json_encode(BASE_URL); ?>;</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('major-incidents.nav.list'), $mayDeclare ? [['label' => t('major-incidents.declare.button'), 'title' => t('major-incidents.declare.title'), 'primary' => true, 'href' => 'view.php?new=1', 'id' => 'miNew']] : []); ?>
    <div class="mi-wrap page-shell-main">
<?php if (!$ready): ?>
        <div class="mi-empty"><?php echo $L('not_ready'); ?></div>
<?php else: ?>
        <div class="mi-bar">
            <input type="search" id="miSearch" placeholder="<?php echo $L('list.search'); ?>" aria-label="<?php echo $L('list.search'); ?>" autocomplete="off">
            <select id="miStatus" aria-label="<?php echo $L('list.status'); ?>">
                <option value=""><?php echo $L('list.all'); ?></option>
                <?php foreach (['active', 'closed', 'resolved', 'stood_down', 'review_open', 'review_overdue'] as $s): ?>
                <option value="<?php echo $s; ?>"<?php echo $status === $s ? ' selected' : ''; ?>><?php echo $L('status_filter.' . $s); ?></option>
                <?php endforeach; ?>
            </select>
            <span class="mi-dim" id="miCount"></span>
        </div>
        <div id="miList"></div>
<?php endif; ?>
    </div>
<?php if ($ready): ?>
    <script src="../assets/js/major-incidents.js?v=7"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=100"></script>
</body>
</html>
