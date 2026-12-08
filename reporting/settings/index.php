<?php
/**
 * Reporting -> Settings (6.3.0).
 *
 * The things an administrator SETS about background jobs, moved off the Background jobs
 * log so that page is only health and history:
 *   - the built-in scheduler: whether it runs, and the one scheduled task that starts it;
 *   - the timezone note for Docker;
 *   - "Start due jobs while somebody has FreeITSM open" (#233's fallback).
 * Each job's own schedule stays on its row in Background jobs -> Health (Edit), beside
 * the health it explains.
 *
 * Who: whoever may change what background jobs do - jobHealthMayConfigure(), the same
 * gate api/reporting/job_health.php applies to every save. Stage 2 of Job-Logs-Design
 * (log retention) will add its section here.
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
require_once '../../includes/job_health.php';
$maySet = jobHealthMayConfigure(connectToDatabase(), (int)$_SESSION['analyst_id']);

$current_page = 'settings';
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
    <title><?php echo htmlspecialchars(pageTitle('reporting', t('reporting.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=29">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=97">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        body { --accent: var(--rep-accent, #ca5010); --accent-hover: var(--rep-accent-hover, #a5410a); }
        .settings-shell { display: flex; flex-direction: column; height: 100vh; }
        /* margin:0 - inbox.css gives .container `margin:30px auto`, which would shrink and centre it. */
        .container { flex: 1 1 auto; min-height: 0; overflow-y: auto; max-width: none; width: 100%; margin: 0; padding: 24px 32px 40px; box-sizing: border-box; }
        .container > h1 { font-size: var(--font-size-4xl, 24px); margin: 0 0 18px; color: var(--text, #333); }
        .rs-section { background: var(--surface, #fff); border: 1px solid var(--border, #e0e0e0); border-radius: 8px; padding: 18px 20px; margin-bottom: 18px; }
        .rs-section h2 { font-size: var(--font-size-2xl, 18px); margin: 0 0 6px; color: var(--text, #333); }
        .rs-section > p { margin: 0 0 12px; color: var(--text-dim, #666); font-size: var(--font-size-md, 13px); }
        .rs-section h3 { font-size: var(--font-size-xl, 16px); margin: 18px 0 8px; padding-top: 14px; border-top: 1px solid var(--border, #e0e0e0); color: var(--text, #333); }
        .rs-status { padding: 10px 12px; border-radius: 4px; font-size: var(--font-size-md, 13px); background: var(--surface-2, #f0f0f0); color: var(--text, #333); margin-bottom: 8px; }
        .rs-status.ok { background: var(--success-bg, #d4edda); color: var(--success-text, #155724); }
        .rs-status.warn { background: var(--warning-bg, #fff3cd); color: var(--warning-text, #856404); }
        .rs-status code { display: block; margin-top: 6px; font-size: var(--font-size-sm, 12px); background: var(--surface, #fff); color: var(--text, #333); padding: 4px 8px; border-radius: 3px; overflow-x: auto; white-space: nowrap; user-select: all; }
        .rs-switch { display: flex; gap: 8px; align-items: flex-start; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .rs-hint { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #666); margin: 4px 0 0 24px; line-height: 1.5; }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=196">
</head>
<body data-mobile-module="reporting" data-mobile-page="settings">
    <div class="settings-shell">
    <?php include '../includes/header.php'; ?>
    <div class="container">
        <h1><?php echo $e('reporting.settings.heading'); ?></h1>
        <?php if (!$maySet): ?>
        <div class="rs-section"><p><?php echo $e('reporting.settings.none'); ?></p></div>
        <?php else: ?>
        <div class="rs-section" id="rsJobs">
            <h2><?php echo $e('reporting.jobs.tab'); ?></h2>
            <p><?php echo $e('reporting.settings.jobs_intro'); ?></p>
            <h3><?php echo $e('reporting.settings.scheduler_heading'); ?></h3>
            <div id="rsScheduler"><?php echo $e('reporting.logs.loading'); ?></div>
            <h3><?php echo $e('reporting.settings.fallback_heading'); ?></h3>
            <div id="rsFallback"></div>
        </div>
        <?php endif; ?>
    </div>
    </div>
    <?php if ($maySet): ?>
    <script>
        const API = '../../api/reporting/job_health.php';
        const JT = (k, p) => t('reporting.jobs.' + k, p);
        function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
        function fmtUtc(v) { if (!v) return '-'; const d = parseUTCDate(v); return d && !isNaN(d) ? fmtDateTime(d) : v; }

        // #233: the built-in scheduler - is it running, and the line that starts it. Moved here
        // from Background jobs (6.3.0); Health keeps a one-line status that links to this.
        function schedulerHtml(s) {
            const tz = s.tz_unset ? `<div class="rs-status warn">${esc(JT('scheduler_tz_unset'))}</div>` : '';
            if (s.running) return `<div class="rs-status ok">${esc(JT('scheduler_running', { when: fmtUtc(s.last_beat) }))}</div>` + tz;
            if (s.builtin) return `<div class="rs-status warn">${esc(JT('scheduler_container_silent'))}</div>` + tz;
            const why = s.last_beat ? JT('scheduler_stopped', { when: fmtUtc(s.last_beat) }) : JT('scheduler_none');
            return `<div class="rs-status${s.last_beat ? ' warn' : ''}">${esc(why)}<code>${esc(s.line)}</code></div>` + tz;
        }

        // #233: the fallback - due jobs started from analysts' pages when no scheduled task runs.
        // Off by default; its limits are said here, where it is switched on, not discovered later.
        function fallbackHtml(s) {
            let state = '';
            if (s.fallback) state = s.fallback_beat ? JT('fallback_last', { when: fmtUtc(s.fallback_beat) }) : JT('fallback_not_yet');
            return `<label class="rs-switch"><input type="checkbox" id="jobFallback" ${s.fallback ? 'checked' : ''} onchange="saveFallback(this.checked)"> ${esc(JT('fallback_label'))}</label>
                <div class="rs-hint">${esc(JT('fallback_hint'))}</div>
                ${state ? `<div class="rs-hint">${esc(state)}</div>` : ''}
                ${s.fallback && s.fallback_error ? `<div class="rs-hint">${esc(JT('fallback_error', { when: fmtUtc(s.fallback_error) }))}</div>` : ''}`;
        }

        async function load() {
            try {
                const d = await (await fetch(API + '?view=health')).json();
                if (!d.success) throw new Error(d.error || '');
                document.getElementById('rsScheduler').innerHTML = schedulerHtml(d.scheduler);
                document.getElementById('rsFallback').innerHTML = fallbackHtml(d.scheduler);
            } catch (e) {
                document.getElementById('rsScheduler').innerHTML = `<div class="rs-status warn">${esc(t('reporting.logs.load_error', { error: e.message }))}</div>`;
            }
        }

        async function saveFallback(on) {
            const d = await (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                                               body: JSON.stringify({ action: 'fallback', on }) })).json();
            if (!d.success) alert(d.error || '');
            load();
        }

        load();
    </script>
    <?php endif; ?>
    <script src="../../assets/js/mobile.js?v=87"></script>
</body>
</html>
