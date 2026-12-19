<?php
/**
 * Purchase orders - help (7.0.0, discussion #559). The house help-page style (help.css,
 * scroll-spy, numbered sections - wiki "Help page house style"); the text is in
 * lang/<locale>/purchase-orders.php under help.*.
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
requireModuleAccess('purchase-orders');
$current_page = 'help';
$path_prefix = '../';
$translationNamespaces = ['common', 'purchase-orders'];
$sections = ['intro', 'dash', 'register', 'docs', 'links', 'approvals', 'approving', 'record',
             'tax', 'budgets', 'ordering', 'sending', 'lines', 'companies',   // 7.0.0 stage 3
             'fill', 'askai',                                                  // 7.0.0 stage 4: the PO assistant
             'everywhere', 'connected', 'settings', 'perms', 'next'];   // 7.0.0 stage 2: approvals, approving, record, connected
$h = function (string $k) { return htmlspecialchars(t('purchase-orders.help.' . $k)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('purchase-orders', t('purchase-orders.nav.help'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=31">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
    <link rel="stylesheet" href="../assets/css/help.css?v=6">
    <link rel="stylesheet" href="../assets/css/purchase-orders.css?v=16">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=196">
</head>
<body data-mobile-module="purchase-orders" data-mobile-page="purchase-orders-help">
    <?php include 'includes/header.php'; ?>

    <div class="help-container">
        <div class="help-sidebar">
            <h3><?php echo htmlspecialchars(t('purchase-orders.title')); ?></h3>
            <?php $n = 0; foreach ($sections as $id): $n++; ?>
            <a href="#<?php echo $id; ?>" class="help-nav-link<?php echo $n === 1 ? ' active' : ''; ?>" data-section="<?php echo $id; ?>">
                <span class="help-nav-num"><?php echo $n; ?></span>
                <?php echo $h($id . '_title'); ?>
            </a>
            <?php endforeach; ?>
        </div>

        <div class="help-main" id="helpMain">
            <div class="help-hero">
                <h2><?php echo $h('intro_title'); ?></h2>
                <p><?php echo $h('intro_body'); ?></p>
            </div>
            <div class="help-content">
                <?php $n = 0; foreach ($sections as $id): $n++; ?>
                <div class="help-section" id="<?php echo $id; ?>">
                    <div class="help-section-header">
                        <span class="help-section-num"><?php echo $n; ?></span>
                        <div><h3><?php echo $h($id . '_title'); ?></h3></div>
                    </div>
                    <p><?php echo $h($id . '_body'); ?></p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <script>
        // Scroll-spy: highlight the section in view (the house help-page script).
        const helpMain = document.getElementById('helpMain');
        const navLinks = document.querySelectorAll('.help-nav-link');
        const sections = [];
        navLinks.forEach(link => {
            const el = document.getElementById(link.dataset.section);
            if (el) sections.push({ id: link.dataset.section, el });
        });
        helpMain.addEventListener('scroll', function () {
            const scrollTop = helpMain.scrollTop;
            let current = sections[0] ? sections[0].id : null;
            for (const s of sections) if (s.el.offsetTop - 200 <= scrollTop) current = s.id;
            navLinks.forEach(link => link.classList.toggle('active', link.dataset.section === current));
        });
        navLinks.forEach(link => link.addEventListener('click', function (e) {
            e.preventDefault();
            const el = document.getElementById(this.dataset.section);
            if (el) helpMain.scrollTo({ top: helpMain.scrollTop + (el.getBoundingClientRect().top - helpMain.getBoundingClientRect().top) - 20, behavior: 'smooth' });
        }));
    </script>
    <script src="../assets/js/mobile.js?v=87"></script>
</body>
</html>
