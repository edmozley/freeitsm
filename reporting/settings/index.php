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
 *
 * Ask AI (Job-Logs-Design, point 4): the Reporting AI panel - the provider, model and key Ask AI
 * on a job run uses - for whoever may manage that key (administrators).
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
require_once '../../includes/import_log.php';
$mayImports = importLogMayView(connectToDatabase(), (int)$_SESSION['analyst_id']);
// Ask AI about a run (Job-Logs-Design, point 4): Reporting AI's provider, model and key. The key
// spends money and no manifest tab owns it, so analystCanManageAiNamespace() allows administrators only.
require_once '../../includes/settings_keys.php';
require_once '../../includes/ai_settings_panel.php';
$mayAi = analystCanManageAiNamespace(connectToDatabase(), (int)$_SESSION['analyst_id'], 'reporting_ai');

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
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        body { --accent: var(--rep-accent, #ca5010); --accent-hover: var(--rep-accent-hover, #a5410a); }
        .settings-shell { display: flex; flex-direction: column; height: 100vh; }
        /* margin:0 - inbox.css gives .container `margin:30px auto`, which would shrink and centre it. */
        .container { flex: 1 1 auto; min-height: 0; overflow-y: auto; max-width: none; width: 100%; margin: 0; padding: var(--space-6, 24px) var(--space-8, 32px) 40px; box-sizing: border-box; }
        .container > h1 { font-size: var(--font-size-4xl, 24px); margin: 0 0 18px; color: var(--text, #333); }
        .rs-section { background: var(--surface, #fff); border: 1px solid var(--border, #e0e0e0); border-radius: var(--radius-lg, 8px); padding: 18px var(--space-5, 20px); margin-bottom: 18px; }
        .rs-section h2 { font-size: var(--font-size-2xl, 18px); margin: 0 0 6px; color: var(--text, #333); }
        .rs-section > p { margin: 0 0 var(--space-3, 12px); color: var(--text-dim, #666); font-size: var(--font-size-md, 13px); }
        .rs-section h3 { font-size: var(--font-size-xl, 16px); margin: 18px 0 var(--space-2, 8px); padding-top: 14px; border-top: 1px solid var(--border, #e0e0e0); color: var(--text, #333); }
        .rs-status { padding: 10px var(--space-3, 12px); border-radius: var(--radius-sm, 4px); font-size: var(--font-size-md, 13px); background: var(--surface-2, #f0f0f0); color: var(--text, #333); margin-bottom: var(--space-2, 8px); }
        .rs-status.ok { background: var(--success-bg, #d4edda); color: var(--success-text, #155724); }
        .rs-status.warn { background: var(--warning-bg, #fff3cd); color: var(--warning-text, #856404); }
        .rs-status code { display: block; margin-top: 6px; font-size: var(--font-size-sm, 12px); background: var(--surface, #fff); color: var(--text, #333); padding: var(--space-1, 4px) var(--space-2, 8px); border-radius: 3px; overflow-x: auto; white-space: nowrap; user-select: all; }
        .rs-switch { display: flex; gap: var(--space-2, 8px); align-items: flex-start; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .rs-hint { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #666); margin: var(--space-1, 4px) 0 0 var(--space-6, 24px); line-height: 1.5; }
        /* Job logs (Stage 2) */
        .rs-ticks { display: flex; flex-wrap: wrap; gap: 6px 18px; margin: var(--space-1, 4px) 0 6px; }
        .rs-ticks label, .rs-field label { font-size: var(--font-size-md, 13px); color: var(--text, #333); display: flex; align-items: center; gap: 6px; }
        .rs-fields { display: flex; flex-wrap: wrap; gap: 14px 28px; margin: 6px 0 var(--space-1, 4px); }
        .rs-field input[type="number"] { width: 90px; padding: 6px var(--space-2, 8px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px); font: inherit;
                                         background: var(--surface, #fff); color: var(--text, #333); }
        .rs-folder { font-family: ui-monospace, Consolas, monospace; font-size: var(--font-size-sm, 12px); background: var(--surface-2, #f0f0f0);
                     color: var(--text, #333); padding: 6px 10px; border-radius: var(--radius-sm, 4px); display: inline-block; word-break: break-all; }
        .rs-actions { margin-top: 14px; display: flex; gap: 10px; align-items: center; }
        .rs-hint.flush { margin-left: 0; }
        .rs-switch.rs-gap { margin-top: 10px; }
        .rs-saved { font-size: var(--font-size-md, 13px); color: var(--success-text, #155724); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="reporting" data-mobile-page="settings">
    <div class="settings-shell">
    <?php include '../includes/header.php'; ?>
    <div class="container">
        <h1><?php echo $e('reporting.settings.heading'); ?></h1>
        <?php if (!$maySet && !$mayAi): ?>
        <div class="rs-section"><p><?php echo $e('reporting.settings.none'); ?></p></div>
        <?php elseif ($maySet): ?>
        <div class="rs-section" id="rsJobs">
            <h2><?php echo $e('reporting.jobs.tab'); ?></h2>
            <p><?php echo $e('reporting.settings.jobs_intro'); ?></p>
            <h3><?php echo $e('reporting.settings.scheduler_heading'); ?></h3>
            <div id="rsScheduler"><?php echo $e('reporting.logs.loading'); ?></div>
            <h3><?php echo $e('reporting.settings.fallback_heading'); ?></h3>
            <div id="rsFallback"></div>
        </div>
        <div class="rs-section" id="rsLogging">
            <h2><?php echo $e('reporting.logging.heading'); ?></h2>
            <p><?php echo $e('reporting.logging.intro'); ?></p>
            <div id="rsLog"><?php echo $e('reporting.logs.loading'); ?></div>
        </div>
        <?php endif; ?>
        <?php if ($mayImports): // GH #557: verbose import logs, administrators only ?>
        <div class="rs-section" id="rsImports">
            <h2><?php echo $e('reporting.imports.settings_heading'); ?></h2>
            <p><?php echo $e('reporting.imports.settings_intro'); ?></p>
            <div id="rsImp"><?php echo $e('reporting.logs.loading'); ?></div>
        </div>
        <?php endif; ?>
        <?php if ($mayAi): ?>
        <div class="rs-section" id="rsAi">
            <h2><?php echo $e('reporting.ask.settings_heading'); ?></h2>
            <p><?php echo $e('reporting.ask.settings_intro'); ?></p>
            <p><?php echo $e('reporting.ask.settings_privacy'); ?></p>
            <?php renderAiSettingsPanel('reporting_ai'); ?>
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

        // ── Job logs (Job-Logs-Design, Stage 2) ─────────────────────────────
        const LT = (k, p) => t('reporting.logging.' + k, p);
        function sizeText(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.ceil(b / 1024) + ' KB'; }
        function loggingHtml(d) {
            const ticks = d.all_levels.map(lv => `<label><input type="checkbox" name="rsLevel" value="${esc(lv)}"
                ${lv === 'error' || d.levels.includes(lv) ? 'checked' : ''} ${lv === 'error' ? 'disabled' : ''}> ${esc(LT('level_' + lv))}</label>`).join('');
            return `<h3>${esc(LT('what_to_log'))}</h3>
                <div class="rs-ticks">${ticks}</div>
                <div class="rs-hint flush">${esc(LT('levels_hint'))}</div>
                <h3>${esc(LT('where_heading'))}</h3>
                <label class="rs-switch"><input type="checkbox" id="rsLogFiles" ${d.files ? 'checked' : ''}> ${esc(LT('files_label'))}</label>
                <div class="rs-hint">${esc(LT('files_hint'))}</div>
                ${d.dir ? `<div class="rs-hint"><span class="rs-folder">${esc(d.dir)}</span></div>` : ''}
                <div class="rs-hint">${esc(LT(d.dir_from_server ? 'folder_from_server' : 'folder_default'))}</div>
                <label class="rs-switch rs-gap"><input type="checkbox" id="rsLogOutput" ${d.output ? 'checked' : ''}> ${esc(LT('output_label'))}</label>
                <div class="rs-hint">${esc(LT('output_hint'))}</div>
                <h3>${esc(LT('keep_heading'))}</h3>
                <div class="rs-fields">
                    <div class="rs-field"><label>${esc(LT('keep_days_label'))} <input type="number" id="rsKeepDays" min="1" max="3650" value="${+d.keep_days}"></label></div>
                    <div class="rs-field"><label>${esc(LT('max_mb_label'))} <input type="number" id="rsMaxMb" min="1" value="${+d.max_mb}"></label></div>
                </div>
                <div class="rs-hint flush">${esc(LT('keep_hint', { n: d.file_count, size: sizeText(d.used_bytes) }))}</div>
                <div class="rs-actions"><button type="button" class="btn btn-primary" onclick="saveLogging()">${esc(t('common.save'))}</button><span class="rs-saved" id="rsLogSaved" hidden>${esc(LT('saved'))}</span></div>`;
        }
        async function loadLogging() {
            try {
                const d = await (await fetch(API + '?view=logging')).json();
                if (!d.success) throw new Error(d.error || '');
                document.getElementById('rsLog').innerHTML = loggingHtml(d);
            } catch (e) {
                document.getElementById('rsLog').innerHTML = `<div class="rs-status warn">${esc(t('reporting.logs.load_error', { error: e.message }))}</div>`;
            }
        }
        async function saveLogging() {
            const body = {
                action: 'logging',
                levels: Array.from(document.querySelectorAll('input[name="rsLevel"]:checked')).map(c => c.value),
                files: document.getElementById('rsLogFiles').checked,
                output: document.getElementById('rsLogOutput').checked,
                keep_days: document.getElementById('rsKeepDays').value,
                max_mb: document.getElementById('rsMaxMb').value
            };
            const d = await (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();
            if (!d.success) { alert(d.error || ''); return; }
            const ok = document.getElementById('rsLogSaved');
            ok.hidden = false;
            setTimeout(() => { ok.hidden = true; }, 2500);
        }

        async function saveFallback(on) {
            const d = await (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                                               body: JSON.stringify({ action: 'fallback', on }) })).json();
            if (!d.success) alert(d.error || '');
            load();
        }

        // ── Imports (GH #557): log every import in detail ────────────────────
        const IT = (k, p) => t('reporting.imports.' + k, p);
        async function loadImportsSetting() {
            const el = document.getElementById('rsImp');
            if (!el) return;
            try {
                const d = await (await fetch('../../api/reporting/import_logs.php?view=settings')).json();
                if (!d.success) throw new Error(d.error || '');
                el.innerHTML = `<label class="rs-switch"><input type="checkbox" id="rsImpOn" ${d.on ? 'checked' : ''}> ${esc(IT('switch_label'))}</label>
                    <div class="rs-hint">${esc(IT('switch_hint'))}</div>
                    ${d.ready ? '' : `<div class="rs-hint">${esc(IT('not_ready'))}</div>`}
                    <h3>${esc(LT('keep_heading'))}</h3>
                    <div class="rs-fields"><div class="rs-field"><label>${esc(LT('keep_days_label'))} <input type="number" id="rsImpDays" min="1" max="3650" value="${+d.keep_days}"></label></div></div>
                    <div class="rs-hint flush">${esc(IT('keep_hint', { n: d.runs }))} <a href="../logs/imports/">${esc(IT('open_log'))}</a></div>
                    <div class="rs-actions"><button type="button" class="btn btn-primary" onclick="saveImportsSetting()">${esc(t('common.save'))}</button><span class="rs-saved" id="rsImpSaved" hidden>${esc(LT('saved'))}</span></div>`;
            } catch (e) {
                el.innerHTML = `<div class="rs-status warn">${esc(t('reporting.logs.load_error', { error: e.message }))}</div>`;
            }
        }
        async function saveImportsSetting() {
            const body = { action: 'settings', on: document.getElementById('rsImpOn').checked, keep_days: document.getElementById('rsImpDays').value };
            const d = await (await fetch('../../api/reporting/import_logs.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();
            if (!d.success) { alert(d.error || ''); return; }
            const ok = document.getElementById('rsImpSaved');
            ok.hidden = false;
            setTimeout(() => { ok.hidden = true; }, 2500);
        }

        load();
        loadLogging();
        loadImportsSetting();
    </script>
    <?php endif; ?>
    <?php if ($mayAi): ?><script src="../../assets/js/ai-settings.js?v=6"></script><?php endif; ?>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
