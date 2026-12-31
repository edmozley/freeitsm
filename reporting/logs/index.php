<?php
/**
 * Reporting -> Logs - the landing: one card per log (6.3.0).
 *
 * Each log opens full screen at its own address - logins/, email/, jobs/ (the shared
 * view is includes/log_page.php). API activity stays on System -> API with the keys it
 * belongs to; its card links there, for administrators only.
 *
 * Until 6.3.0 the logs were tabs on this page: ?tab=jobs is sent to jobs/ so the links
 * in Watchtower cards, notices, e-mails and bookmarks still land.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('reporting');

if (($_GET['tab'] ?? '') === 'jobs') {
    header('Location: jobs/', true, 301);
    exit;
}

require_once '../../includes/job_health.php';
require_once '../../includes/import_log.php';
$conn = connectToDatabase();
$importsVisible = importLogMayView($conn, (int)$_SESSION['analyst_id']);
$importsOn = $importsVisible && importLogSettings($conn)['on'];
$jobsVisible = jobHealthMayView($conn, (int)$_SESSION['analyst_id']);
// The Background jobs card says whether anything needs attention - the same summary
// Watchtower reads. A failed read says so rather than claiming all is well.
$jobsNote = null;
if ($jobsVisible) {
    try {
        $sum = jobHealthSummary($conn);
        $jobsNote = $sum['healthy'] ? ['ok', t('reporting.logs.card_jobs_ok')]
                                    : ['warn', t('reporting.logs.card_jobs_bad', ['n' => count($sum['unhealthy'])])];
    } catch (Throwable $e) {
        error_log('logs landing: ' . $e->getMessage());
        $jobsNote = ['warn', t('reporting.logs.card_jobs_unknown')];
    }
}

$current_page = 'logs';
$path_prefix = '../../';
$translationNamespaces = ['common', 'reporting'];
$e = fn(string $k, array $p = []) => htmlspecialchars(t($k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('reporting', t('reporting.logs.heading'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        /* The Reporting landing's cards (reporting/index.php), so the two look alike. */
        body { --accent: var(--rep-accent, #ca5010); --accent-hover: var(--rep-accent-hover, #a5410a); }
        .reporting-landing { flex: 1; display: flex; align-items: center; justify-content: center; background: var(--app-bg, #f5f7fa); }
        .landing-content { text-align: center; max-width: 700px; }
        @media (min-width: 769px) {
            .landing-content { width: 100%; max-width: 1160px; padding: var(--space-6, 24px) var(--space-8, 32px); box-sizing: border-box; }
            .report-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: var(--space-6, 24px); }
            .report-card { width: auto; min-width: 0; padding: 36px 28px; }
        }
        .landing-content h2 { font-size: var(--font-size-4xl, 24px); color: var(--text, #333); margin: 0 0 var(--space-2, 8px) 0; }
        .landing-content .subtitle { font-size: var(--font-size-lg, 14px); color: var(--text-dim, #888); margin: 0 0 40px 0; }
        .report-cards { display: flex; gap: var(--space-6, 24px); justify-content: center; }
        .report-card {
            background: var(--surface, #fff); border-radius: 12px; padding: 40px 36px;
            box-shadow: 0 2px 12px var(--shadow, rgba(0,0,0,0.08)); text-decoration: none; color: inherit;
            width: 280px; transition: transform 0.15s, box-shadow 0.15s; border: 2px solid transparent;
        }
        .report-card:hover { transform: translateY(-3px); box-shadow: 0 8px 20px var(--shadow, rgba(0,0,0,0.14)); border-color: var(--rep-accent, #ca5010); }
        .report-card svg { color: var(--rep-accent, #ca5010); margin-bottom: var(--space-4, 16px); }
        .report-card h3 { margin: 0 0 var(--space-2, 8px) 0; font-size: var(--font-size-2xl, 18px); color: var(--text, #333); hyphens: auto; overflow-wrap: break-word; }
        .report-card p { margin: 0; font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); line-height: 1.5; }
        .report-card .card-note { display: inline-block; margin-top: var(--space-3, 12px); padding: 2px 10px; border-radius: var(--radius-xl, 10px); font-size: var(--font-size-sm, 12px); font-weight: 600; }
        .report-card .card-note.ok { background: var(--success-bg, #e6f4ea); color: var(--success-text, #1e7e34); }
        .report-card .card-note.warn { background: var(--warning-bg, #fff4e5); color: var(--warning-text, #9a5b00); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> block (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="reporting" data-mobile-page="rep-landing">
    <?php include '../includes/header.php'; ?>

    <div class="main-container reporting-landing">
        <div class="landing-content">
            <h2><?php echo $e('reporting.logs.heading'); ?></h2>
            <p class="subtitle"><?php echo $e('reporting.logs.subtitle'); ?></p>

            <div class="report-cards">
                <a href="logins/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path><polyline points="10 17 15 12 10 7"></polyline><line x1="15" y1="12" x2="3" y2="12"></line>
                    </svg>
                    <h3><?php echo $e('reporting.logs.tab_login'); ?></h3>
                    <p><?php echo $e('reporting.logs.card_login_desc'); ?></p>
                </a>

                <a href="email/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline>
                    </svg>
                    <h3><?php echo $e('reporting.logs.tab_email_import'); ?></h3>
                    <p><?php echo $e('reporting.logs.card_email_desc'); ?></p>
                </a>

                <?php if ($importsVisible): // GH #557: verbose import logs, administrators only ?>
                <a href="imports/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><polyline points="9 15 12 18 15 15"></polyline><line x1="12" y1="11" x2="12" y2="18"></line>
                    </svg>
                    <h3><?php echo $e('reporting.logs.tab_imports'); ?></h3>
                    <p><?php echo $e('reporting.logs.card_imports_desc'); ?></p>
                    <span class="card-note <?php echo $importsOn ? 'ok' : 'warn'; ?>"><?php echo $e($importsOn ? 'reporting.imports.card_on' : 'reporting.imports.card_off'); ?></span>
                </a>
                <?php endif; ?>

                <?php if ($jobsVisible): ?>
                <a href="jobs/" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>
                    </svg>
                    <h3><?php echo $e('reporting.jobs.tab'); ?></h3>
                    <p><?php echo $e('reporting.logs.card_jobs_desc'); ?></p>
                    <?php if ($jobsNote): ?><span class="card-note <?php echo $jobsNote[0]; ?>"><?php echo htmlspecialchars($jobsNote[1]); ?></span><?php endif; ?>
                </a>
                <?php endif; ?>

                <?php if (sessionIsAdmin()): // GH #287: the API's own log lives on System -> API, beside the keys ?>
                <a href="../../system/api/?tab=activity" class="report-card">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="16 18 22 12 16 6"></polyline><polyline points="8 6 2 12 8 18"></polyline>
                    </svg>
                    <h3><?php echo $e('reporting.logs.tab_api_activity'); ?></h3>
                    <p><?php echo $e('reporting.logs.card_api_desc'); ?></p>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
