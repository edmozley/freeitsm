<?php
/**
 * Reporting - Landing page with links to reporting areas
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
requireModuleAccess('reporting');
I18n::initFromSession();
Tz::init();

$current_page = 'reporting';
$path_prefix = '../';
$translationNamespaces = ['common', 'reporting'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('reporting')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <style>
        /* Module accent (rust-orange) — drives card hover/icon, focus rings,
           shared .btn primaries. */
        body { --accent: var(--rep-accent, #ca5010); --accent-hover: var(--rep-accent-hover, #a5410a); }

        .reporting-landing {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--app-bg, #f5f7fa);
        }

        .landing-content {
            text-align: center;
            max-width: 700px;
        }

        /* 🔴 Four cards, not three. The row was sized for three 280px cards in a
           700px box; Report Packs made it four (~1,190px), so the browser shrank
           each card by a different amount depending on its text - uneven widths
           and descriptions wrapping a word or two to a line. An even grid in a
           box wide enough for four, two-by-two on a narrower window rather than
           squeezed. Desktop widths only: the phone layer (mobile.css LAYER 35)
           stacks these with flex-direction, which a grid would ignore (§27). */
        @media (min-width: 769px) {
            .landing-content {
                width: 100%;
                max-width: 1160px;
                padding: var(--space-6, 24px) var(--space-8, 32px);
                box-sizing: border-box;
            }
            .report-cards {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
                gap: var(--space-6, 24px);
            }
            .report-card {
                width: auto;
                min-width: 0;
                padding: 36px 28px;
            }
        }

        .landing-content h2 {
            font-size: var(--font-size-4xl, 24px);
            color: var(--text, #333);
            margin: 0 0 var(--space-2, 8px) 0;
        }

        .landing-content .subtitle {
            font-size: var(--font-size-lg, 14px);
            color: var(--text-dim, #888);
            margin: 0 0 40px 0;
        }

        .report-cards {
            display: flex;
            gap: var(--space-6, 24px);
            justify-content: center;
        }

        .report-card {
            background: var(--surface, #fff);
            border-radius: 12px;
            padding: 40px 36px;
            box-shadow: 0 2px 12px var(--shadow, rgba(0,0,0,0.08));
            text-decoration: none;
            color: inherit;
            width: 280px;
            transition: transform 0.15s, box-shadow 0.15s;
            border: 2px solid transparent;
        }

        .report-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 20px var(--shadow, rgba(0,0,0,0.14));
            border-color: var(--rep-accent, #ca5010);
        }

        .report-card svg {
            color: var(--rep-accent, #ca5010);
            margin-bottom: var(--space-4, 16px);
        }

        .report-card h3 {
            margin: 0 0 var(--space-2, 8px) 0;
            font-size: var(--font-size-2xl, 18px);
            color: var(--text, #333);
            /* a long compound word (German "Benutzeranmeldungen") breaks inside the card, hyphenated by <html lang> */
            hyphens: auto;
            overflow-wrap: break-word;
        }

        .report-card p {
            margin: 0;
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #888);
            line-height: 1.5;
        }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> block, or a rule at
         equal specificity loses on document order (Techniques §9). -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=216">
</head>
<body data-mobile-module="reporting" data-mobile-page="rep-landing">
    <?php include 'includes/header.php'; ?>

    <div class="main-container reporting-landing">
        <div class="landing-content">
            <h2><?php echo htmlspecialchars(t('reporting.landing.heading')); ?></h2>
            <p class="subtitle"><?php echo htmlspecialchars(t('reporting.landing.subtitle')); ?></p>

            <div class="report-cards">
                <a href="packs/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M8 3h9l4 4v12a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"></path>
                        <path d="M3 7v13a2 2 0 0 0 2 2h11"></path>
                        <line x1="10" y1="9" x2="15" y2="9"></line>
                        <line x1="10" y1="17" x2="10" y2="13"></line>
                        <line x1="13.5" y1="17" x2="13.5" y2="11"></line>
                        <line x1="17" y1="17" x2="17" y2="14"></line>
                    </svg>
                    <h3><?php echo htmlspecialchars(t('reporting.landing.packs_title')); ?></h3>
                    <p><?php echo htmlspecialchars(t('reporting.landing.packs_desc')); ?></p>
                </a>

                <a href="logs/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <polyline points="14 2 14 8 20 8"></polyline>
                        <line x1="16" y1="13" x2="8" y2="13"></line>
                        <line x1="16" y1="17" x2="8" y2="17"></line>
                        <polyline points="10 9 9 9 8 9"></polyline>
                    </svg>
                    <h3><?php echo htmlspecialchars(t('reporting.landing.logs_title')); ?></h3>
                    <p><?php echo htmlspecialchars(t('reporting.landing.logs_desc')); ?></p>
                </a>

                <a href="tickets/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="20" x2="18" y2="10"></line>
                        <line x1="12" y1="20" x2="12" y2="4"></line>
                        <line x1="6" y1="20" x2="6" y2="14"></line>
                    </svg>
                    <h3><?php echo htmlspecialchars(t('reporting.landing.tickets_title')); ?></h3>
                    <p><?php echo htmlspecialchars(t('reporting.landing.tickets_desc')); ?></p>
                </a>

                <?php if (moduleIsEnabled(connectToDatabase(), 'assets')): // GH #217: device data - not while Assets is switched off ?>
                <a href="intune/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                        <line x1="8" y1="21" x2="16" y2="21"></line>
                        <line x1="12" y1="17" x2="12" y2="21"></line>
                    </svg>
                    <h3><?php echo htmlspecialchars(t('reporting.landing.intune_title')); ?></h3>
                    <p><?php echo htmlspecialchars(t('reporting.landing.intune_desc')); ?></p>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <script src="../assets/js/mobile.js?v=100"></script>
</body>
</html>
