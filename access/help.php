<?php
/**
 * Access - help (Access-Module-Design). Same house style as every module's guide
 * (help.css, scroll-spy, numbered sections - wiki "Help page house style"), data-driven
 * like Files' help: the section list below, the text in lang/<locale>/access.php.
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
requireModuleAccess('access');

$current_page = 'help';
$path_prefix = '../';
$translationNamespaces = ['common', 'access'];

// id => number of paragraphs (access.help.<id>.p1 ... pN).
$sections = [
    'overview'    => 2,
    'moved'       => 2,
    'services'    => 6,   // p5: access for somebody else (GH #572); p6: access approvers (GH #574)
    'members'     => 3,
    'directory'   => 2,
    'portal'      => 2,
    'permissions' => 3,   // p3: the four narrower permissions (GH #566)
    'reviews'         => 4,   // Access reviews (stage 2)
    'reviewing'       => 3,
    'review_settings' => 4,
    'review_record'   => 3,
    'privileged'      => 3,   // stage 3
    'leavers'         => 2,
    'elsewhere'       => 3,
    'limited'         => 3,   // stage 4
    'policy_first'    => 2,
    'how_to'          => 2,
];
$h = fn(string $k, array $p = []) => htmlspecialchars(t('access.help.' . $k, $p));
/** Paragraph text may carry `code` in backticks and **bold**. */
$para = fn(string $k) => preg_replace(['/\*\*([^*]+)\*\*/', '/`([^`]+)`/'], ['<strong>$1</strong>', '<code>$1</code>'], htmlspecialchars(t('access.help.' . $k)));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('access', t('access.nav.help'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/help.css?v=6">
    <style>
        /* The only thing a help page should need to say for itself: its colour (the
           Access header's, includes/module-colors.php - the module has no token set). */
        body {
            --accent:       #155e75;
            --accent-hover: #164e63;
            --accent-soft:  var(--info-bg, #e0f2fe);
            --on-accent:    #ffffff;
        }
    </style>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="access" data-mobile-page="access-help">
    <?php include 'includes/header.php'; ?>

    <div class="help-container">
        <div class="help-sidebar">
            <h3><?php echo $h('guide'); ?></h3>
            <?php $n = 0; foreach ($sections as $id => $_): $n++; ?>
            <a href="#<?php echo $id; ?>" class="help-nav-link<?php echo $n === 1 ? ' active' : ''; ?>" data-section="<?php echo $id; ?>">
                <span class="help-nav-num"><?php echo $n; ?></span>
                <?php echo $h($id . '.nav'); ?>
            </a>
            <?php endforeach; ?>
        </div>

        <div class="help-main" id="helpMain">
            <div class="help-hero">
                <h2><?php echo $h('hero_heading'); ?></h2>
                <p><?php echo $h('hero_sub'); ?></p>
            </div>
            <div class="help-content">
                <?php $n = 0; foreach ($sections as $id => $paras): $n++; ?>
                <div class="help-section" id="<?php echo $id; ?>">
                    <div class="help-section-header">
                        <span class="help-section-num"><?php echo $n; ?></span>
                        <div>
                            <h3><?php echo $h($id . '.title'); ?></h3>
                            <p><?php echo $h($id . '.intro'); ?></p>
                        </div>
                    </div>
                    <?php for ($i = 1; $i <= $paras; $i++): ?>
                    <p><?php echo $para($id . '.p' . $i); ?></p>
                    <?php endfor; ?>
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
            let current = sections[0]?.id;
            for (const s of sections) if (s.el.offsetTop - 200 <= scrollTop) current = s.id;
            navLinks.forEach(link => link.classList.toggle('active', link.dataset.section === current));
        });
        function goTo(id, behavior) {
            const el = document.getElementById(id);
            if (!el) return;
            const containerTop = helpMain.getBoundingClientRect().top;
            helpMain.scrollTo({ top: helpMain.scrollTop + (el.getBoundingClientRect().top - containerTop) - 20, behavior: behavior });
            navLinks.forEach(l => l.classList.toggle('active', l.dataset.section === id));
        }
        navLinks.forEach(link => {
            link.addEventListener('click', function (e) {
                e.preventDefault();
                goTo(this.dataset.section, 'smooth');
            });
        });
        // help.php#moved lands on that section.
        if (location.hash) goTo(location.hash.slice(1), 'auto');
        window.addEventListener('hashchange', () => goTo(location.hash.slice(1), 'smooth'));
    </script>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
