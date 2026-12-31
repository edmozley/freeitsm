<?php
/**
 * System - Landing page with links to system areas
 */
session_start();
require_once '../config.php';
require_once '../includes/i18n.php';
require_once '../includes/functions.php';
require_once '../includes/theme.php';
require_once '../includes/tenancy.php';
require_once 'includes/areas.php';
require_once '../includes/timezone.php';
require_once '../includes/storage_persistence.php';
require_once '../includes/version.php';
I18n::initFromSession();
Tz::init();

// Issue #109. Under Docker, updating rebuilds the container and destroys anything
// inside it that is not on a volume — and the loss is unrecoverable once it has
// happened, because the old container is removed with the files still in it. So
// the only useful place to say anything is here, on a screen an administrator is
// already looking at, BEFORE they run the update. A wiki page reaches nobody who
// has not already lost the data.
//
// ⚠️ Not dismissible. FreeITSM's convention is that warnings can be dismissed and
// errors cannot (#1112), and this is the second kind: dismissing it would not make
// the files any safer, and the next update would still take them.
$storageReport = ['applicable' => false, 'at_risk' => 0];
try { $storageReport = storagePersistenceReport(); } catch (Throwable $e) { /* never break the page over a diagnostic */ }
$storageAtRisk = !empty($storageReport['applicable']) && $storageReport['at_risk'] > 0;

// Background jobs (#182). A stopped job is silent - that is the whole problem the
// issue describes - so the page administrators already open says so. A warning,
// not an error: it can be fixed or marked "not used here", and the notice goes.
$jobsNotice = null;
try {
    require_once '../includes/job_health.php';
    $jobsSummary = jobHealthSummary(connectToDatabase());
    if (!$jobsSummary['healthy']) $jobsNotice = $jobsSummary['unhealthy'];
} catch (Throwable $e) { /* never break the page over a diagnostic */ }

// Some areas are gated on a runtime condition the registry can't evaluate.
// 'multitenant' (e.g. the email routing test) stays invisible at N=1.
$isMultiTenant = false;
try { $isMultiTenant = isMultiTenant(connectToDatabase()); } catch (Exception $e) { $isMultiTenant = false; }

// Filter the registry down to the areas this install should show.
$inContainer = storagePersistenceInContainer();
$systemAreas = array_filter(getSystemAreas(), function ($area) use ($isMultiTenant, $inContainer) {
    if (($area['requires'] ?? '') === 'multitenant') return $isMultiTenant;
    if (($area['requires'] ?? '') === 'container') return $inContainer;
    return true;
});

// Links with a secret in them (password resets) are only built on an address an
// administrator has really used - remember this one (includes/public_url.php).
try {
    require_once '../includes/public_url.php';
    publicOriginRemember(connectToDatabase(), (int)($_SESSION['analyst_id'] ?? 0));
} catch (Throwable $e) { /* never break the page over it */ }

$current_page = 'system';
require_once __DIR__ . '/includes/page_gate.php';
$path_prefix = '../';
$translationNamespaces = ['common', 'system'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <style>
        /* System module accent (blue-grey) — shared primitives pick this up. */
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

        .system-landing {
            flex: 1;
            display: flex;
            justify-content: center;
            align-items: flex-start;
            background: #f5f7fa;
            overflow-y: auto;
        }

        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */

        .landing-version {
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #888);
            margin: 6px 0 0 0;
        }

        .landing-version a {
            color: inherit;
            text-decoration: underline;
            text-underline-offset: 2px;
        }

        .landing-version a:hover { color: var(--sys-accent, #546e7a); }

        .system-search {
            position: relative;
            max-width: 420px;
            margin: 0 0 var(--space-6, 24px);
        }

        .system-search input {
            width: 100%;
            padding: 11px 14px 11px 40px;
            border: 1px solid #d6dde3;
            border-radius: var(--radius-lg, 8px);
            font-size: var(--font-size-lg, 14px);
            background: var(--surface, #fff);
            color: var(--text, #333);
            box-sizing: border-box;
            transition: border-color 0.15s, box-shadow 0.15s;
        }

        .system-search input:focus {
            outline: none;
            border-color: var(--sys-accent, #546e7a);
            box-shadow: 0 0 0 3px rgba(84,110,122,0.12);
        }

        .system-search svg {
            position: absolute;
            left: 13px;
            top: 50%;
            transform: translateY(-50%);
            width: 18px;
            height: 18px;
            color: #9aa7b0;
            pointer-events: none;
        }

        .system-no-results {
            display: none;
            color: var(--text-dim, #888);
            font-size: var(--font-size-lg, 14px);
            margin-top: var(--space-2, 8px);
        }

        /* Each card sits in a wrapper so a search can hang a panel of matching
           settings off it: a link cannot hold other links, so the panel is the
           card's sibling rather than its child. */
        .system-card-wrap {
            position: relative;
            display: flex;
        }
        .system-card-wrap > .system-card { flex: 1; }
        .system-card-wrap.is-hidden {
            display: none;
        }

        /* The count in the corner while searching - "2 settings". It never
           changes a card's height, which is the point: the list itself only
           appears over the card, on hover, focus or a tap. */
        .card-match-badge {
            display: none;
            position: absolute;
            top: 10px;
            right: 10px;
            z-index: 2;
            padding: 2px var(--space-2, 8px);
            border-radius: var(--radius-pill, 999px);
            border: none;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            line-height: 1.6;
            background: var(--sys-accent, #546e7a);
            color: var(--sys-on-accent, #fff);
            cursor: pointer;
        }
        .system-card-wrap.has-matches .card-match-badge { display: block; }

        .card-matches {
            display: none;
            position: absolute;
            left: 8px;
            right: 8px;
            top: calc(100% - 10px);
            z-index: 20;
            text-align: left;
            background: var(--surface, #fff);
            border: 1px solid var(--border, #dde3e8);
            border-radius: var(--radius-lg, 8px);
            box-shadow: 0 8px 24px var(--shadow, rgba(0,0,0,0.16));
            padding: var(--space-2, 8px) 6px;
        }
        .system-card-wrap.has-matches:hover .card-matches,
        .system-card-wrap.has-matches:focus-within .card-matches,
        .system-card-wrap.has-matches.open .card-matches { display: block; }
        .system-card-wrap.has-matches:hover,
        .system-card-wrap.has-matches:focus-within,
        .system-card-wrap.has-matches.open { z-index: 21; }
        .card-matches-label {
            font-size: var(--font-size-xs, 11px);
            text-transform: uppercase;
            letter-spacing: .6px;
            color: var(--text-dim, #888);
            padding: 0 var(--space-2, 8px) var(--space-1, 4px);
        }
        .card-matches a {
            display: block;
            padding: 6px var(--space-2, 8px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            color: var(--text, #333);
            text-decoration: none;
        }
        .card-matches a:hover,
        .card-matches a:focus { background: var(--surface-3, #f1f4f6); outline: none; }
        .card-matches mark {
            background: transparent;
            color: var(--sys-accent, #546e7a);
            font-weight: 700;
        }

        /* By topic / A-Z, beside the search (system/includes/areas.php: systemAreaGroups()). */
        .system-tools { display: flex; align-items: center; justify-content: flex-start; gap: var(--space-3, 12px); flex-wrap: wrap; margin: 0 0 var(--space-6, 24px); }
        .system-tools .system-search { margin: 0; flex: 0 1 420px; }
        .system-order { display: inline-flex; border: 1px solid var(--border, #d6dde3); border-radius: var(--radius-lg, 8px); overflow: hidden; background: var(--surface, #fff); }
        .system-order button { font: inherit; font-size: var(--font-size-md, 13px); padding: 9px 14px; border: none; background: none; color: var(--text-dim, #667); cursor: pointer; }
        .system-order button + button { border-left: 1px solid var(--border, #d6dde3); }
        .system-order button[aria-pressed="true"] { background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); }
        /* A group's heading: the whole row, quiet, so the cards stay the thing to look at. */
        .system-group-head { grid-column: 1 / -1; text-align: left; font-size: var(--font-size-sm, 12px); font-weight: 600; text-transform: uppercase;
            letter-spacing: 0.06em; color: var(--text-dim, #7a8790); padding: 0 2px 6px; margin-top: var(--space-3, 12px);
            border-bottom: 1px solid var(--border-soft, #e3e8ec); }
        .system-group-head.first { margin-top: 0; }
        .system-group-head.is-hidden { display: none; }
        .system-cards {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
            gap: var(--space-4, 16px);
            text-align: center;
        }

        .system-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-xl, 10px);
            padding: var(--space-5, 20px) 18px;
            box-shadow: 0 2px 12px var(--shadow, rgba(0,0,0,0.08));
            text-decoration: none;
            color: inherit;
            transition: transform 0.15s, box-shadow 0.15s;
            border: 2px solid transparent;
        }

        .system-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.12);
            border-color: var(--sys-accent, #546e7a);
        }

        .system-card svg {
            width: 30px;
            height: 30px;
            color: var(--sys-accent, #546e7a);
            margin-bottom: 10px;
        }

        .system-card h3 {
            margin: 0 0 6px 0;
            font-size: var(--font-size-xl, 16px);
            color: var(--text, #333);
        }

        .system-card p {
            margin: 0;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            line-height: 1.45;
        }

        /* Help card — visually distinct from the admin areas. The indigo is the
           help area's identity colour, so it stays put in both modes. */
        .system-card--help {
            background: linear-gradient(135deg, #ffffff 0%, #eef2ff 100%);
            border-color: #c7d2fe;
        }
        .system-card--help svg { color: #6366f1; }
        .system-card--help:hover { border-color: #6366f1; }

        /* ---- Dark mode: pale washes / off-token greys that would glow ---- */
        [data-theme-mode="dark"] .system-landing {
            background: var(--app-bg, #14171c);
        }
        [data-theme-mode="dark"] .system-search input {
            border-color: var(--border, #343b45);
        }
        [data-theme-mode="dark"] .system-search input:focus {
            box-shadow: 0 0 0 3px rgba(144,164,174,0.20);
        }
        [data-theme-mode="dark"] .system-search svg {
            color: var(--text-faint, #79818b);
        }
        [data-theme-mode="dark"] .system-card {
            border-color: var(--border, #343b45);
        }
        [data-theme-mode="dark"] .system-card--help {
            background: linear-gradient(135deg, var(--surface, #1e2228) 0%, #262a3d 100%);
            border-color: #4b4f78;
        }
        [data-theme-mode="dark"] .system-card--help svg { color: #a5b4fc; }
        [data-theme-mode="dark"] .system-card--help:hover { border-color: #a5b4fc; }

        /* Issue #109 — files that an update will destroy. Literal colours with an
           explicit dark override, matching the rest of this page: the theme has no
           bare --danger token and a phantom var() renders as nothing at all. */
        .storage-alert {
            text-align: left;
            margin: 0 0 28px;
            padding: var(--space-4, 16px) 18px;
            background: #fdecea;
            border: 1px solid #f5c2c0;
            border-left: 4px solid #c0392b;
            border-radius: var(--radius-md, 6px);
            color: #7d1f16;
            font-size: var(--font-size-md, 13px);
            line-height: 1.55;
        }
        .storage-alert__title { font-weight: 700; font-size: var(--font-size-lg, 14px); margin-bottom: 6px; }
        .storage-alert p { margin: 0 0 var(--space-2, 8px); }
        .storage-alert__list { margin: 0 0 10px; padding-left: 18px; }
        .storage-alert__list li { margin-bottom: 3px; }
        .storage-alert__list code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: var(--font-size-sm, 12px);
            background: rgba(192, 57, 43, 0.10);
            padding: 1px 5px;
            border-radius: 3px;
            margin-right: 6px;
        }
        .storage-alert__critical { font-weight: 600; }
        .storage-alert__act { font-weight: 600; margin-bottom: 10px; }
        .storage-alert__link {
            display: inline-block;
            padding: 7px 14px;
            background: #c0392b;
            color: #fff;
            border-radius: 5px;
            font-weight: 600;
            text-decoration: none;
        }
        .storage-alert__link:hover { background: #a93226; }

        [data-theme-mode="dark"] .storage-alert {
            background: #3b1512;
            border-color: #7d2e26;
            border-left-color: #e74c3c;
            color: #f3c7c2;
        }
        [data-theme-mode="dark"] .storage-alert__list code { background: rgba(231, 76, 60, 0.18); }

        /* #182 - background jobs that need attention. Amber: a warning, not an error. */
        .jobs-alert {
            text-align: left;
            margin: 0 0 28px;
            padding: var(--space-4, 16px) 18px;
            background: #fff8e1;
            border: 1px solid #f3d99b;
            border-left: 4px solid #d97706;
            border-radius: var(--radius-md, 6px);
            color: #6b4705;
            font-size: var(--font-size-md, 13px);
            line-height: 1.55;
        }
        .jobs-alert p { margin: 0 0 var(--space-2, 8px); }
        .jobs-alert__link { display: inline-block; padding: 7px 14px; background: #d97706; color: #fff; border-radius: 5px; font-weight: 600; text-decoration: none; }
        .jobs-alert__link:hover { background: #b45309; }
        [data-theme-mode="dark"] .jobs-alert { background: #33270d; border-color: #6b4f16; border-left-color: #f59e0b; color: #f6dfae; }
        [data-theme-mode="dark"] .storage-alert__link { background: #c0392b; color: #fff; }
        /* The header is taller than the 48px inbox.css assumes (calc(100vh - 48px)), which put the
           bottom of this page below the window. As the tickets inbox does: the body is a column,
           the header takes its real height and the page fills the rest. Desktop only;
           mobile.css has its own layout. */
        @media (min-width: 769px) {
            body { display: flex; flex-direction: column; }
            body > .header { flex-shrink: 0; }
            body > .main-container { height: auto; flex: 1 1 auto; min-height: 0; }
            /* The content box is the scroller, as on the other System pages, so the
               scrollbar sits inside .sys-page instead of narrowing it. */
            .system-landing { overflow-y: hidden; }
            .landing-content { align-self: stretch; min-height: 0; overflow-y: auto; }
        }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
    <?php echo Tz::scriptTag(); ?>
    <!-- $translationNamespaces was being prepared above and then never shipped, so
         window.t did not exist on this page and the notification bell threw on its
         first line rather than fetching anything. Same fault as GH #78. -->
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script src="../assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-module="system" data-mobile-page="system-landing">
    <?php include 'includes/header.php'; ?>

    <div class="main-container system-landing">
        <div class="landing-content sys-page">

            <?php if ($storageAtRisk): ?>
            <?php /* The count and the folder names are the whole message: "some files"
                     is ignorable, "6 folders, including your screen recordings" is not. */ ?>
            <div class="storage-alert" role="alert">
                <div class="storage-alert__title">
                    <?php echo htmlspecialchars(t('system.storage_alert.title', ['n' => $storageReport['at_risk']])); ?>
                </div>
                <p><?php echo htmlspecialchars(t('system.storage_alert.body')); ?></p>
                <ul class="storage-alert__list">
                    <?php foreach ($storageReport['directories'] as $d): ?>
                        <?php if ($d['status'] !== 'at_risk') continue; ?>
                        <li>
                            <code><?php echo htmlspecialchars($d['rel']); ?></code>
                            <span><?php echo htmlspecialchars($d['label']); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!empty($storageReport['critical_at_risk'])): ?>
                    <p class="storage-alert__critical"><?php echo htmlspecialchars(t('system.storage_alert.encryption_key')); ?></p>
                <?php endif; ?>
                <p class="storage-alert__act"><?php echo htmlspecialchars(t('system.storage_alert.act_first')); ?></p>
                <a class="storage-alert__link" href="debug-tools/d013/"><?php echo htmlspecialchars(t('system.storage_alert.run_d013')); ?></a>
            </div>
            <?php endif; ?>

            <?php if ($jobsNotice): ?>
            <div class="jobs-alert" role="status">
                <div class="storage-alert__title"><?php echo htmlspecialchars(t('reporting.jobs.notice_title')); ?></div>
                <p><?php echo htmlspecialchars(t('reporting.jobs.notice_body')); ?></p>
                <ul class="storage-alert__list">
                    <?php foreach ($jobsNotice as $j): ?>
                    <li><strong><?php echo htmlspecialchars($j['name']); ?></strong> - <?php echo htmlspecialchars(t('reporting.jobs.status_' . $j['status'])); ?>
                        (<?php echo htmlspecialchars($j['affects']); ?>)</li>
                    <?php endforeach; ?>
                </ul>
                <a class="jobs-alert__link" href="../reporting/logs/jobs/"><?php echo htmlspecialchars(t('reporting.jobs.card_link')); ?></a>
            </div>
            <?php endif; ?>

            <div class="sys-page-head"><div>
                <h1 class="sys-title"><?php echo htmlspecialchars(t('system.landing.heading')); ?></h1>
                <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.landing.subtitle')); ?></p>

                <?php /* Discussion #92: the version an operator is running, on a screen they
                         already open, linked to what changed. Plain text, not a badge — it is
                         reference information, not something to act on. */ ?>
                <p class="landing-version">
                    <?php echo htmlspecialchars(t('system.landing.version')); ?>
                    <a href="<?php echo htmlspecialchars(freeitsmReleaseUrl()); ?>"
                       target="_blank" rel="noopener noreferrer"><?php echo htmlspecialchars(freeitsmVersion()); ?></a>
                </p>
            </div></div>

            <div class="system-tools">
            <div class="system-search">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="11" r="8"></circle>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
                <input type="text" id="systemSearch" autocomplete="off" autofocus
                       placeholder="<?php echo htmlspecialchars(t('system.landing.search_placeholder')); ?>"
                       aria-label="<?php echo htmlspecialchars(t('system.landing.search_placeholder')); ?>">
            </div>
            <?php /* By topic: a heading per group, the cards in their registry order.
                     A-Z: by the translated title, no headings. Remembered in this browser. */ ?>
            <div class="system-order" role="group" aria-label="<?php echo htmlspecialchars(t('system.landing.order_label')); ?>">
                <button type="button" data-order="topic" aria-pressed="true"><?php echo htmlspecialchars(t('system.landing.order_topic')); ?></button>
                <button type="button" data-order="az" aria-pressed="false"><?php echo htmlspecialchars(t('system.landing.order_az')); ?></button>
            </div>
            </div>

            <?php $areaSettings = systemAreaSettings();
            $areaGroups = systemAreaGroups();
            $groupList = [];
            foreach ($areaGroups as $gk => $gl) $groupList[] = ['key' => $gk, 'label' => t($gl)]; ?>
            <div class="system-cards" id="systemCards"
                 data-groups="<?php echo htmlspecialchars(json_encode($groupList, JSON_UNESCAPED_UNICODE)); ?>"
                 data-match-one="<?php echo htmlspecialchars(t('system.landing.match_one')); ?>"
                 data-match-many="<?php echo htmlspecialchars(t('system.landing.match_many')); ?>">
                <!-- Help is rendered directly (not from the areas registry) so it
                     appears here but never recurses onto the help landing. -->
                <div class="system-card-wrap" data-search="help guides guide documentation how to setup instructions manual sso single sign-on" data-url="help/" data-settings="[]" data-pinned="1" data-group="start" data-index="0" data-title="<?php echo htmlspecialchars(t('system.landing.help_title')); ?>">
                <a href="help/" class="system-card system-card--help">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
                        <line x1="12" y1="17" x2="12.01" y2="17"></line>
                    </svg>
                    <h3><?php echo htmlspecialchars(t('system.landing.help_title')); ?></h3>
                    <p><?php echo htmlspecialchars(t('system.landing.help_desc')); ?></p>
                </a>
                </div>
                <?php $areaIndex = 0; foreach ($systemAreas as $area): $areaIndex++; ?>
                    <?php
                    $title = t($area['title']);
                    $desc  = t($area['desc']);
                    // Keywords are i18n keys; an undefined one is dropped by
                    // systemAreaKeywords() so it never pollutes the search haystack.
                    $kw = systemAreaKeywords($area);
                    $haystack = mb_strtolower(trim($title . ' ' . $desc . ' ' . $kw));
                    // The settings inside this card, by the page's own headings,
                    // so a search can find one and link straight to it (#2293).
                    $settings = [];
                    foreach ($areaSettings[$area['url']] ?? [] as [$sid, $skey]) {
                        $label = $skey[0] === '=' ? substr($skey, 1) : t($skey);
                        if ($label === '' || $label === $skey) continue;
                        $settings[] = ['id' => $sid, 'label' => $label];
                    }
                    ?>
                    <div class="system-card-wrap" data-search="<?php echo htmlspecialchars($haystack); ?>"
                         data-group="<?php echo htmlspecialchars(isset($areaGroups[$area['group'] ?? '']) ? $area['group'] : 'other'); ?>"
                         data-index="<?php echo $areaIndex; ?>" data-title="<?php echo htmlspecialchars($title); ?>"
                         data-url="<?php echo htmlspecialchars($area['url']); ?>"
                         data-settings="<?php echo htmlspecialchars(json_encode($settings, JSON_UNESCAPED_UNICODE)); ?>">
                    <a href="<?php echo htmlspecialchars($area['url']); ?>" class="system-card">
                        <?php echo systemAreaIcon($area['icon']); ?>
                        <h3><?php echo htmlspecialchars($title); ?></h3>
                        <p><?php echo htmlspecialchars($desc); ?></p>
                    </a>
                    <?php if ($settings): ?>
                    <button type="button" class="card-match-badge" aria-haspopup="true"></button>
                    <div class="card-matches" role="menu">
                        <div class="card-matches-label"><?php echo htmlspecialchars(t('system.landing.match_heading')); ?></div>
                        <div class="card-matches-list"></div>
                    </div>
                    <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="system-no-results" id="systemNoResults"><?php echo htmlspecialchars(t('system.landing.no_results')); ?></p>
        </div>
    </div>

    <script>
    (function () {
        var input = document.getElementById('systemSearch');
        var grid  = document.getElementById('systemCards');
        var cards = Array.prototype.slice.call(document.querySelectorAll('#systemCards .system-card-wrap'));
        var noResults = document.getElementById('systemNoResults');
        if (!input) return;

        // Each card's own settings (#2293), parsed once: [{id, label, hay}].
        cards.forEach(function (card) {
            var list = [];
            try { list = JSON.parse(card.getAttribute('data-settings') || '[]'); } catch (e) {}
            card._settings = list.map(function (s) { return { id: s.id, label: s.label, hay: s.label.toLowerCase() }; });
        });

        function countText(n) {
            return n === 1 ? grid.getAttribute('data-match-one')
                           : grid.getAttribute('data-match-many').replace('{n}', n);
        }

        // The label with the typed text marked - built from text nodes, never HTML.
        function labelWithMark(a, label, q) {
            var at = label.toLowerCase().indexOf(q);
            if (at < 0) { a.textContent = label; return; }
            var mark = document.createElement('mark');
            mark.textContent = label.substr(at, q.length);
            a.appendChild(document.createTextNode(label.substr(0, at)));
            a.appendChild(mark);
            a.appendChild(document.createTextNode(label.substr(at + q.length)));
        }

        // ── By topic / A-Z ───────────────────────────────────────────────────
        var groups = [];
        try { groups = JSON.parse(grid.getAttribute('data-groups') || '[]'); } catch (e) {}
        var heads = {};
        groups.forEach(function (g) {
            var h = document.createElement('div');
            h.className = 'system-group-head';
            h.setAttribute('role', 'heading');
            h.setAttribute('aria-level', '2');
            h.textContent = g.label;
            heads[g.key] = h;
        });
        var orderButtons = Array.prototype.slice.call(document.querySelectorAll('.system-order button'));
        var order = 'topic';
        try { if (localStorage.getItem('system_cards_order') === 'az') order = 'az'; } catch (e) {}

        function layout() {
            orderButtons.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-order') === order ? 'true' : 'false'); });
            Object.keys(heads).forEach(function (k) { if (heads[k].parentNode) heads[k].parentNode.removeChild(heads[k]); });
            var pinned = cards.filter(function (c) { return c.getAttribute('data-pinned'); });
            var rest = cards.filter(function (c) { return !c.getAttribute('data-pinned'); });
            var lang = document.documentElement.lang || undefined;
            if (order === 'az') {
                rest.sort(function (a, b) { return a.getAttribute('data-title').localeCompare(b.getAttribute('data-title'), lang, { sensitivity: 'base' }); });
                pinned.concat(rest).forEach(function (c) { grid.appendChild(c); });
                return;
            }
            var first = true;
            groups.forEach(function (g) {
                var inGroup = cards.filter(function (c) { return c.getAttribute('data-group') === g.key; })
                                   .sort(function (a, b) { return a.getAttribute('data-index') - b.getAttribute('data-index'); });
                if (!inGroup.length) return;
                heads[g.key].classList.toggle('first', first);
                first = false;
                grid.appendChild(heads[g.key]);
                inGroup.forEach(function (c) { grid.appendChild(c); });
            });
        }
        // A heading whose group the search has emptied goes with it.
        function headsFollow() {
            if (order === 'az') return;
            Object.keys(heads).forEach(function (k) {
                var any = cards.some(function (c) { return c.getAttribute('data-group') === k && !c.classList.contains('is-hidden'); });
                heads[k].classList.toggle('is-hidden', !any);
            });
        }
        orderButtons.forEach(function (b) {
            b.addEventListener('click', function () {
                order = b.getAttribute('data-order');
                try { localStorage.setItem('system_cards_order', order); } catch (e) {}
                layout();
                headsFollow();
            });
        });
        layout();

        function filter() {
            var q = input.value.trim().toLowerCase();
            var shown = 0;
            cards.forEach(function (card) {
                var own = q === '' || (card.getAttribute('data-search') || '').indexOf(q) !== -1;
                var hits = q === '' ? [] : card._settings.filter(function (s) { return s.hay.indexOf(q) !== -1; });
                var match = own || hits.length > 0;
                card.classList.toggle('is-hidden', !match);
                card.classList.toggle('has-matches', hits.length > 0);
                card.classList.remove('open');
                card._hits = hits;
                var badge = card.querySelector('.card-match-badge');
                var list  = card.querySelector('.card-matches-list');
                if (badge && list) {
                    badge.textContent = hits.length ? countText(hits.length) : '';
                    list.textContent = '';
                    var url = card.getAttribute('data-url');
                    hits.forEach(function (s) {
                        var a = document.createElement('a');
                        a.href = url + '#' + s.id;
                        a.setAttribute('role', 'menuitem');
                        labelWithMark(a, s.label, q);
                        list.appendChild(a);
                    });
                }
                if (match) shown++;
            });
            noResults.style.display = shown === 0 ? 'block' : 'none';
            headsFollow();
        }

        // A tap on the count opens the list - a phone has no hover. Opening one
        // closes the rest, and a tap anywhere else closes it.
        grid.addEventListener('click', function (e) {
            var badge = e.target.closest('.card-match-badge');
            cards.forEach(function (c) { if (!badge || c !== badge.parentNode) c.classList.remove('open'); });
            if (badge) badge.parentNode.classList.toggle('open');
        });

        input.addEventListener('input', filter);
        // Enter on a single remaining card opens it - or, when exactly one of its
        // settings matched, that setting.
        input.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            var visible = cards.filter(function (c) { return !c.classList.contains('is-hidden'); });
            if (visible.length !== 1) return;
            var c = visible[0], hits = c._hits || [];
            window.location.href = c.getAttribute('data-url') + (hits.length === 1 ? '#' + hits[0].id : '');
        });
    })();
    </script>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
