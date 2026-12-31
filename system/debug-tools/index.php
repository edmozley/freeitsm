<?php
/**
 * System - Debug Tools landing.
 *
 * A searchable catalogue of diagnostics (same live-filter pattern as the System
 * landing). Each card opens that tool's own page at <slug>/index.php. The list
 * is driven by the registry in includes/tools.php.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once 'includes/tools.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
I18n::initFromSession();
Tz::init();

$current_page = 'debug-tools';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . $path_prefix . 'auth/login.php');
    exit;
}

$debugTools = getDebugTools();
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.debug.heading'))); ?></title>
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/inbox.css?v=99">
    <style>
        body {
            /* System is the FIRST module whose DARK accent is a LIGHT colour (#90a4ae).
               inbox.css renders .btn-primary/.add-btn as background:var(--accent) +
               color:var(--on-accent) — and the global --on-accent stays WHITE in dark.
               So pinning --accent alone would put white text on a light button. Pin
               --on-accent too: it flips to near-black in dark. */
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }

        .debug-landing { flex: 1; display: flex; justify-content: center; align-items: flex-start; background: var(--app-bg, #f5f7fa); overflow-y: auto; }
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page on .landing-content). */

        /* Pale blue "how it works" wash — not an accent-soft value, so it keeps its
           light colours and gets a dark override at the end of this block. */
        .intro-card { margin: 0 0 26px; background: #e8f4fd; border: 1px solid #90caf9; border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px) var(--space-4, 16px); display: flex; align-items: flex-start; gap: var(--space-3, 12px); text-align: left; }
        .intro-card svg { color: #1976d2; flex-shrink: 0; margin-top: 2px; }
        .intro-card .intro-text { font-size: var(--font-size-md, 13px); color: #1565c0; line-height: 1.5; }
        .intro-card .intro-text strong { color: #0d47a1; }

        .debug-search { position: relative; max-width: 420px; margin: 0 0 30px; }
        .debug-search input { width: 100%; padding: 11px 14px 11px 40px; border: 1px solid var(--border, #d6dde3); border-radius: var(--radius-lg, 8px); font-size: var(--font-size-lg, 14px); background: var(--surface, #fff); color: var(--text, #333); box-sizing: border-box; transition: border-color 0.15s, box-shadow 0.15s; }
        .debug-search input::placeholder { color: var(--text-faint, #999); }
        .debug-search input:focus { outline: none; border-color: var(--sys-accent, #546e7a); box-shadow: 0 0 0 3px rgba(84,110,122,0.12); }
        .debug-search svg { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); width: 18px; height: 18px; color: var(--text-faint, #9aa7b0); pointer-events: none; }

        .debug-no-results { display: none; text-align: center; color: var(--text-dim, #888); font-size: var(--font-size-lg, 14px); margin-top: var(--space-2, 8px); }

        .debug-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: var(--space-4, 16px); }
        .debug-card { background: var(--surface, #fff); border-radius: var(--radius-xl, 10px); padding: var(--space-5, 20px) 18px; box-shadow: 0 2px 12px var(--shadow, rgba(0,0,0,0.08)); text-decoration: none; color: inherit; transition: transform 0.15s, box-shadow 0.15s; border: 2px solid transparent; display: flex; flex-direction: column; }
        .debug-card:hover { transform: translateY(-4px); box-shadow: 0 6px 20px rgba(0,0,0,0.12); border-color: var(--sys-accent, #546e7a); }
        .debug-card.is-hidden { display: none; }
        .debug-card-top { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
        .debug-card-top svg { width: 26px; height: 26px; color: var(--sys-accent, #546e7a); flex-shrink: 0; }
        .debug-card-id { background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); font-size: var(--font-size-xs, 11px); font-weight: 700; letter-spacing: 0.5px; padding: 3px var(--space-2, 8px); border-radius: var(--radius-sm, 4px); font-family: 'Consolas', monospace; }
        .debug-card-cat { margin-left: auto; font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: 0.8px; color: var(--text-dim, #888); background: var(--surface-3, #f5f5f5); padding: 3px 7px; border-radius: var(--radius-sm, 4px); }
        .debug-card h3 { margin: 0 0 5px; font-size: var(--font-size-xl, 16px); color: var(--text, #333); }
        .debug-card p { margin: 0; font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); line-height: 1.45; }

        /* ---- Dark overrides ---- */
        [data-theme-mode="dark"] .intro-card { background: #1b2a45; border-color: #2f4a75; }
        [data-theme-mode="dark"] .intro-card svg { color: #93c5fd; }
        [data-theme-mode="dark"] .intro-card .intro-text { color: #bfd7f5; }
        [data-theme-mode="dark"] .intro-card .intro-text strong { color: #e6eefb; }
        /* The header is taller than the 48px inbox.css assumes (calc(100vh - 48px)), which put the
           bottom of this page below the window. As the tickets inbox does: the body is a column,
           the header takes its real height and the page fills the rest. Desktop only;
           mobile.css has its own layout. */
        @media (min-width: 769px) {
            body { display: flex; flex-direction: column; }
            body > .header { flex-shrink: 0; }
            body > .main-container { height: auto; flex: 1 1 auto; min-height: 0; }
            /* The .sys-page box scrolls, not its parent, so a long card list's
               scrollbar does not take 8px off the page's width. */
            .debug-landing { overflow: hidden; }
            .debug-landing > .landing-content { align-self: stretch; min-height: 0; overflow-y: auto; }
        }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=222">
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo $path_prefix; ?>assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-module="system" data-mobile-page="debug-tools">
    <?php include '../includes/header.php'; ?>

    <div class="main-container debug-landing">
        <div class="landing-content sys-page">
            <div class="sys-page-head"><div>
                <h1 class="sys-title"><?php echo htmlspecialchars(t('system.debug.heading')); ?></h1>
                <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.debug.intro')); ?></p>
            </div></div>

            <div class="intro-card">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line>
                </svg>
                <div class="intro-text">
                    <strong><?php echo htmlspecialchars(t('system.debug.how_label')); ?></strong> <?php echo t('system.debug.how_text', ['run' => '<strong>' . htmlspecialchars(t('system.debug.run')) . '</strong>', 'copy' => '<strong>' . htmlspecialchars(t('system.debug.copy')) . '</strong>']); ?>
                </div>
            </div>

            <div class="debug-search">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
                <input type="text" id="debugSearch" autocomplete="off" autofocus
                       placeholder="<?php echo htmlspecialchars(t('system.debug.search_placeholder')); ?>"
                       aria-label="<?php echo htmlspecialchars(t('system.debug.search_placeholder')); ?>">
            </div>

            <div class="debug-cards" id="debugCards">
                <?php foreach ($debugTools as $tool):
                    $haystack = mb_strtolower(trim($tool['id'] . ' ' . $tool['title'] . ' ' . $tool['category'] . ' ' . $tool['desc'] . ' ' . ($tool['keywords'] ?? '')));
                ?>
                    <a href="<?php echo htmlspecialchars($tool['slug']); ?>/" class="debug-card" data-search="<?php echo htmlspecialchars($haystack); ?>">
                        <div class="debug-card-top">
                            <?php echo debugToolIcon($tool['icon'] ?? ''); ?>
                            <span class="debug-card-id"><?php echo htmlspecialchars($tool['id']); ?></span>
                            <span class="debug-card-cat"><?php echo htmlspecialchars($tool['category']); ?></span>
                        </div>
                        <h3><?php echo htmlspecialchars($tool['title']); ?></h3>
                        <p><?php echo htmlspecialchars($tool['desc']); ?></p>
                    </a>
                <?php endforeach; ?>
            </div>

            <p class="debug-no-results" id="debugNoResults"><?php echo htmlspecialchars(t('system.debug.no_results')); ?></p>
        </div>
    </div>

    <script>
    (function () {
        var input = document.getElementById('debugSearch');
        var cards = Array.prototype.slice.call(document.querySelectorAll('#debugCards .debug-card'));
        var noResults = document.getElementById('debugNoResults');
        if (!input) return;

        function filter() {
            var q = input.value.trim().toLowerCase();
            var shown = 0;
            cards.forEach(function (card) {
                var match = q === '' || (card.getAttribute('data-search') || '').indexOf(q) !== -1;
                card.classList.toggle('is-hidden', !match);
                if (match) shown++;
            });
            noResults.style.display = shown === 0 ? 'block' : 'none';
        }

        input.addEventListener('input', filter);
        // Enter on a single remaining match jumps straight into it.
        input.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            var visible = cards.filter(function (c) { return !c.classList.contains('is-hidden'); });
            if (visible.length === 1) window.location.href = visible[0].getAttribute('href');
        });
    })();
    </script>
    <script src="../../assets/js/mobile.js?v=106"></script>
</body>
</html>
