<?php
/**
 * Reporting -> Logs -> a background job run's log (Job-Logs-Design, Stage 2).
 *
 * reporting/logs/view/?run=N - opened from the Log icon on a Job history row, or the
 * Log button in a run's window, in a NEW TAB: the browser gives moving, resizing and
 * two runs side by side for free, where floating windows inside the page would be
 * something else to build and keep working on a phone.
 *
 * The lines come from api/reporting/job_health.php?view=log - read from a byte offset,
 * so Follow live asks every 2 seconds only for what was written since (the browser's
 * "tail -f"). Same table look as the other logs, so a file's lines and the database's
 * rows read alike. Who may open it: whoever may see job health (jobHealthMayView()).
 *
 * Problems (Job-Logs-Design, point 4): a panel beside the log - the run's failed sources and
 * items, exact line counts and every distinct error and warning, worked out in code by
 * includes/job_run_digest.php (api/reporting/job_ask.php?view=problems). Each error has Show
 * (filter the log to it) and Write (a Knowledge article drafted from it, so Ask AI finds it
 * next time - decision 4b). Ask sends the digest to Reporting AI (includes/job_ask.php).
 */
session_start();
require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/i18n.php';
require_once __DIR__ . '/../../../includes/theme.php';
require_once __DIR__ . '/../../../includes/timezone.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('reporting');
require_once __DIR__ . '/../../../includes/job_health.php';
if (!jobHealthMayView(connectToDatabase(), (int)$_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'reporting/logs/');
    exit;
}
$runId = max(0, (int)($_GET['run'] ?? 0));

$current_page = 'logs';
$path_prefix = '../../../';
$translationNamespaces = ['common', 'reporting'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('reporting', t('reporting.logging.viewer_title', ['id' => $runId]))); ?></title>
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/action-row.css?v=6">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo $path_prefix; ?>assets/js/tz.js?v=5"></script>
    <script src="<?php echo $path_prefix; ?>assets/js/i18n.js?v=4"></script>
    <style>
        body { --accent: var(--rep-accent, #ca5010); --accent-hover: var(--rep-accent-hover, #a5410a); }
        /* The header is ~62px, not inbox.css's 48px: a column body (as reporting/logs/includes/log_page.php). */
        @media (min-width: 769px) {
            body[data-mobile-page="rep-log-view"] { display: flex; flex-direction: column; }
            body[data-mobile-page="rep-log-view"] > .header { flex-shrink: 0; }
            body[data-mobile-page="rep-log-view"] > .main-container { height: auto; flex: 1 1 auto; min-height: 0; }
        }
        .lv-outer { flex: 1; overflow: hidden; background: var(--app-bg, #f5f7fa); }
        /* The Logs pages' button (reporting/logs/includes/log_page.php keeps its own copy). */
        .refresh-btn { background: var(--rep-accent, #ca5010); color: var(--on-accent, #fff); border: 1px solid transparent; padding: var(--space-2, 8px) var(--space-4, 16px);
                       border-radius: var(--radius-sm, 4px); cursor: pointer; font: inherit; font-size: var(--font-size-lg, 14px); }
        .refresh-btn:hover { background: var(--rep-accent-hover, #a5410a); }
        .refresh-btn[aria-pressed="false"] { background: var(--surface, #fff); color: var(--text, #333); border-color: var(--border, #ddd); }
        .refresh-btn[aria-pressed="false"]:hover { background: var(--surface-hover, #f3f4f6); }
        .lv-container { flex: 1 1 auto; min-width: 0; padding: var(--space-4, 16px) 30px var(--space-4, 16px); display: flex; flex-direction: column; height: 100%; box-sizing: border-box; min-height: 0; }
        .lv-header { display: flex; justify-content: space-between; align-items: center; gap: 14px; flex-wrap: wrap; margin-bottom: 14px; flex-shrink: 0; }
        .lv-title { display: flex; align-items: center; gap: 14px; min-width: 0; }
        .lv-title h2 { font-size: var(--font-size-4xl, 24px); color: var(--text, #333); margin: 0; }
        .lv-tools { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        a.refresh-btn { text-decoration: none; display: inline-block; }
        .lv-select { font: inherit; font-size: var(--font-size-md, 13px); padding: 7px 10px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px);
                     background: var(--surface, #fff); color: var(--text, #333); }
        .lv-meta { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: -4px 0 var(--space-3, 12px); font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); flex-shrink: 0; }
        .lv-content { background: var(--surface, #fff); border-radius: var(--radius-lg, 8px); box-shadow: 0 2px 8px var(--shadow, rgba(0,0,0,0.1)); overflow-y: auto; flex: 1; min-height: 0; }
        .lv-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .lv-table th { position: sticky; top: 0; background: var(--surface-2, #f8f9fa); padding: 10px 14px; text-align: left; font-weight: 600;
                       color: var(--text, #333); border-bottom: 2px solid var(--border, #ddd); white-space: nowrap; }
        .lv-table td { padding: 6px 14px; border-bottom: 1px solid var(--border-soft, #eee); color: var(--text, #444); vertical-align: top; }
        .lv-table td.lv-time { white-space: nowrap; color: var(--text-muted, #666); font-variant-numeric: tabular-nums; }
        .lv-table td.lv-msg { font-family: ui-monospace, Consolas, monospace; white-space: pre-wrap; word-break: break-word; }
        .lv-level { padding: 2px var(--space-2, 8px); border-radius: 3px; font-size: var(--font-size-sm, 12px); font-weight: 600; white-space: nowrap; display: inline-block; }
        .lv-level.error   { background: var(--danger-bg, #f8d7da); color: var(--danger-text, #721c24); }
        .lv-level.warning { background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); }
        .lv-level.success { background: var(--success-bg, #d4edda); color: var(--success-text, #155724); }
        .lv-level.info    { background: var(--info-bg, #e0f2fe); color: var(--info-text, #075985); }
        .lv-level.detail  { background: var(--surface-2, #f3f4f6); color: var(--text-muted, #666); }
        .lv-empty { padding: 40px var(--space-5, 20px); text-align: center; color: var(--text-muted, #666); }
        .lv-pill { padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-sm, 12px); font-weight: 600; background: var(--surface-2, #f3f4f6); color: var(--text, #333); }
        .lv-pill.running { background: var(--info-bg, #e0f2fe); color: var(--info-text, #075985); }
        .lv-pill.ok { background: var(--success-bg, #d4edda); color: var(--success-text, #155724); }
        .lv-pill.partial { background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); }
        .lv-pill.failed { background: var(--danger-bg, #f8d7da); color: var(--danger-text, #721c24); }
        .lv-table mark { background: var(--warning-bg, #fef3c7); color: inherit; }
        /* Problems panel (Job-Logs-Design, point 4) */
        .lv-body { flex: 1; min-height: 0; display: flex; gap: var(--space-4, 16px); }
        .lv-body > .lv-content { flex: 1 1 auto; min-width: 0; }
        .lv-aside { flex: 0 0 420px; overflow-y: auto; background: var(--surface, #fff); border-radius: var(--radius-lg, 8px); box-shadow: 0 2px 8px var(--shadow, rgba(0,0,0,0.1));
                    padding: var(--space-4, 16px) 18px; box-sizing: border-box; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .lv-aside[hidden] { display: none; }
        .lv-aside h3 { font-size: var(--font-size-xl, 16px); margin: 0 0 6px; }
        .lv-aside h4 { font-size: var(--font-size-lg, 14px); margin: 18px 0 6px; }
        .lv-aside p { margin: 0 0 var(--space-2, 8px); }
        .lv-muted { color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }
        .lv-list { margin: 0 0 var(--space-2, 8px); padding-left: 18px; }
        .lv-list li { margin-bottom: var(--space-1, 4px); word-break: break-word; }
        .lv-group { border: 1px solid var(--border-soft, #eee); border-radius: var(--radius-md, 6px); padding: var(--space-2, 8px) 10px; margin-bottom: var(--space-2, 8px); }
        .lv-group-head { display: flex; align-items: center; gap: var(--space-2, 8px); flex-wrap: wrap; }
        .lv-group-msg { font-family: ui-monospace, Consolas, monospace; white-space: pre-wrap; word-break: break-word; margin: 6px 0; }
        .lv-group-actions { display: flex; gap: 6px; align-items: center; margin-top: 6px; }
        .lv-mini { background: var(--surface, #fff); color: var(--text, #333); border: 1px solid var(--border, #ddd); padding: 3px 10px; border-radius: var(--radius-sm, 4px);
                   cursor: pointer; font: inherit; font-size: var(--font-size-sm, 12px); }
        .lv-mini:hover { background: var(--surface-hover, #f3f4f6); }
        .lv-ask textarea { width: 100%; box-sizing: border-box; min-height: 64px; font: inherit; font-size: var(--font-size-md, 13px); padding: var(--space-2, 8px) 10px; resize: vertical;
                           border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); background: var(--surface, #fff); color: var(--text, #333); }
        .lv-ask .refresh-btn:disabled { opacity: .6; cursor: default; }
        .lv-answer { margin-top: 10px; padding: 10px var(--space-3, 12px); background: var(--surface-2, #f8f9fa); border-radius: var(--radius-md, 6px); line-height: 1.55; word-break: break-word; }
        .lv-answer ul { margin: 0 0 var(--space-2, 8px); padding-left: var(--space-5, 20px); }
        .lv-answer a { color: var(--accent, #ca5010); }
        @media (max-width: 768px) {
            .lv-container { padding: var(--space-3, 12px); }
            .lv-tools .action-row-search { width: 100%; max-width: none; }
            .lv-table td.lv-time { white-space: normal; }
            /* Problems open on a phone: the panel first, the log below it, the page scrolls.
               Only while it is open (the body class), so the phone view without it is as before. */
            body.lv-problems-open .lv-outer { overflow: visible; }
            body.lv-problems-open .lv-container { height: auto; }
            .lv-body { flex-direction: column; }
            body.lv-problems-open .lv-body > .lv-content { flex: none; max-height: 70vh; }
            .lv-aside { flex: none; order: -1; overflow: visible; }
        }
    </style>
</head>
<body data-mobile-module="reporting" data-mobile-page="rep-log-view">
    <?php include __DIR__ . '/../../includes/header.php'; ?>

    <div class="main-container lv-outer">
        <div class="lv-container">
            <div class="lv-header">
                <div class="lv-title">
                    <a class="refresh-btn" href="../jobs/?tab=history" title="<?php echo htmlspecialchars(t('reporting.jobs.tab_history')); ?>"><?php echo htmlspecialchars(t('common.back')); ?></a>
                    <h2 id="lvTitle"><?php echo htmlspecialchars(t('reporting.logging.viewer_title', ['id' => $runId])); ?></h2>
                </div>
                <div class="lv-tools">
                    <input type="search" id="lvSearch" class="action-row-search" placeholder="<?php echo htmlspecialchars(t('reporting.logging.search_placeholder')); ?>" aria-label="<?php echo htmlspecialchars(t('reporting.logging.search_placeholder')); ?>">
                    <select id="lvLevel" class="lv-select" aria-label="<?php echo htmlspecialchars(t('reporting.logging.filter_label')); ?>">
                        <option value="all"><?php echo htmlspecialchars(t('reporting.logging.filter_all')); ?></option>
                        <option value="problems"><?php echo htmlspecialchars(t('reporting.logging.filter_problems')); ?></option>
                        <option value="error"><?php echo htmlspecialchars(t('reporting.logging.filter_errors')); ?></option>
                    </select>
                    <button type="button" class="refresh-btn" id="lvProblems" aria-pressed="false" aria-controls="lvAside" title="<?php echo htmlspecialchars(t('reporting.ask.problems_title')); ?>"><?php echo htmlspecialchars(t('reporting.ask.problems')); ?></button>
                    <button type="button" class="refresh-btn" id="lvFollow" aria-pressed="false" title="<?php echo htmlspecialchars(t('reporting.logging.follow_title')); ?>"><?php echo htmlspecialchars(t('reporting.logging.follow')); ?></button>
                    <a class="refresh-btn" id="lvDownload" href="<?php echo BASE_URL; ?>api/reporting/job_health.php?view=log_download&amp;id=<?php echo $runId; ?>" hidden><?php echo htmlspecialchars(t('reporting.logging.download')); ?></a>
                </div>
            </div>
            <div class="lv-meta" id="lvMeta"></div>
            <div class="lv-body">
                <div class="lv-content" id="lvContent"><div class="lv-empty"><?php echo htmlspecialchars(t('reporting.logging.loading')); ?></div></div>
                <aside class="lv-aside" id="lvAside" aria-label="<?php echo htmlspecialchars(t('reporting.ask.panel_title')); ?>" hidden></aside>
            </div>
        </div>
    </div>

    <script>
    (function () {
        const RUN = <?php echo (int)$runId; ?>;
        const API = '<?php echo BASE_URL; ?>api/reporting/job_health.php?view=log&id=' + RUN;
        const LT = (k, p) => t('reporting.logging.' + k, p);
        const JT = (k, p) => t('reporting.jobs.' + k, p);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const content = document.getElementById('lvContent');
        const search = document.getElementById('lvSearch');
        const level = document.getElementById('lvLevel');
        const follow = document.getElementById('lvFollow');
        let lines = [], next = 0, run = null, timer = null, exists = false;

        /** A UTC log time in the reader's zone. */
        function when(ts) {
            if (!ts) return '';
            const v = ts.replace('T', ' ').replace('Z', '');
            return window.fmtDateTime ? window.fmtDateTime(v) : v;
        }
        // A log line's time needs its seconds: the date in the reader's format, the time to the second in their zone.
        let SEC = null;
        const H12 = /A/.test(((window.DATE_FORMAT || {}).timeTemplate) || '');   // the analyst's own 12 or 24 hour choice
        try { SEC = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { timeZone: window.USER_TIMEZONE || undefined, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: H12 }); } catch (e) { SEC = null; }
        function lineTime(ts) {
            if (!ts) return '';
            const d = new Date(ts);
            if (isNaN(d) || !SEC) return when(ts);
            return (window.fmtDate ? window.fmtDate(ts.replace('T', ' ').replace('Z', '')) + ' ' : '') + SEC.format(d);
        }

        function shown(l) {
            const f = level.value;
            if (f === 'error' && l.level !== 'error') return false;
            if (f === 'problems' && l.level !== 'error' && l.level !== 'warning') return false;
            const q = search.value.trim().toLowerCase();
            return !q || l.msg.toLowerCase().includes(q);
        }

        function rowHtml(l) {
            const q = search.value.trim();
            let msg = esc(l.msg);
            // The search words marked AFTER escaping, matched against the escaped text.
            if (q) msg = msg.replace(new RegExp(esc(q).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi'), m => '<mark>' + m + '</mark>');
            return `<tr><td class="lv-time">${esc(lineTime(l.t))}</td><td><span class="lv-level ${esc(l.level)}">${esc(LT('line_' + l.level))}</span></td><td class="lv-msg">${msg}</td></tr>`;
        }

        function draw() {
            if (!exists) {
                content.innerHTML = `<div class="lv-empty">${esc(LT('no_log'))}</div>`;
                return;
            }
            const list = lines.filter(shown);
            if (!list.length) { content.innerHTML = `<div class="lv-empty">${esc(lines.length ? LT('no_match') : LT('empty'))}</div>`; return; }
            const atBottom = content.scrollTop + content.clientHeight >= content.scrollHeight - 30;
            content.innerHTML = `<table class="lv-table"><thead><tr><th>${esc(LT('col_time'))}</th><th>${esc(LT('col_level'))}</th><th>${esc(LT('col_message'))}</th></tr></thead>
                <tbody>${list.map(rowHtml).join('')}</tbody></table>`;
            // Following: stay at the newest line, unless the reader has scrolled up to read.
            if (follow.getAttribute('aria-pressed') === 'true' && atBottom) content.scrollTop = content.scrollHeight;
        }

        function drawMeta() {
            if (!run) return;
            document.getElementById('lvTitle').textContent = run.job_name + ' #' + run.id;
            document.title = run.job_name + ' #' + run.id;
            document.getElementById('lvMeta').innerHTML =
                `<span class="lv-pill ${esc(run.outcome)}">${esc(JT('outcome_' + run.outcome))}</span>`
                + `<span>${esc(JT('col_started'))}: ${esc(when(run.started_datetime))}</span>`
                + (run.finished_datetime ? `<span>${esc(JT('col_finished'))}: ${esc(when(run.finished_datetime))}</span>` : '')
                + `<span>${esc(LT('line_count', { n: lines.length }))}</span>`;
        }

        async function load() {
            try {
                const r = await fetch(API + '&from=' + next, { headers: { 'Accept': 'application/json' } });
                const d = await r.json();
                if (!d.success) { content.innerHTML = `<div class="lv-empty">${esc(d.error || LT('failed'))}</div>`; setFollow(false); return; }
                run = d.run; exists = d.exists;
                document.getElementById('lvDownload').hidden = !exists;
                const grew = d.lines.length > 0;
                lines = lines.concat(d.lines);
                next = d.next;
                drawMeta();
                if (grew || !content.querySelector('table')) draw();
            } catch (e) {
                content.insertAdjacentHTML('afterbegin', `<div class="lv-empty">${esc(LT('failed'))}</div>`);
            }
        }

        function setFollow(on) {
            follow.setAttribute('aria-pressed', on ? 'true' : 'false');
            clearInterval(timer);
            timer = on ? setInterval(load, 2000) : null;
            if (on) content.scrollTop = content.scrollHeight;
        }

        /* ── Problems and Ask AI (Job-Logs-Design, point 4) ─────────────────────────── */
        const ASK_API = '<?php echo BASE_URL; ?>api/reporting/job_ask.php';
        const KB = '<?php echo BASE_URL; ?>knowledge/';
        const AT = (k, p) => t('reporting.ask.' + k, p);
        const aside = document.getElementById('lvAside');
        const probBtn = document.getElementById('lvProblems');
        let problems = null;

        async function loadProblems() {
            aside.innerHTML = `<p class="lv-muted">${esc(LT('loading'))}</p>`;
            try {
                const r = await fetch(ASK_API + '?view=problems&id=' + RUN, { headers: { 'Accept': 'application/json' } });
                const d = await r.json();
                if (!d.success) { aside.innerHTML = `<p>${esc(d.error || LT('failed'))}</p>`; return; }
                problems = d;
                drawProblems();
            } catch (e) {
                aside.innerHTML = `<p>${esc(LT('failed'))}</p>`;
            }
        }

        function itemList(list) {
            return `<ul class="lv-list">${list.map(i => `<li><strong>${esc(i.label)}</strong>: ${esc(i.message)}</li>`).join('')}</ul>`;
        }

        function drawProblems() {
            const d = problems, log = d.log, lv = log.levels || {};
            let h = `<h3>${esc(AT('panel_title'))}</h3>`;
            h += log.exists ? `<p class="lv-muted">${esc(AT('summary', { lines: log.lines, errors: lv.error || 0, warnings: lv.warning || 0 }))}</p>`
                              + (log.cut ? `<p class="lv-muted">${esc(AT('cut'))}</p>` : '')
                            : `<p class="lv-muted">${esc(AT('no_log'))}</p>`;
            if (d.sources.failed.length) h += `<h4>${esc(AT('sources_failed', { n: d.sources.failed.length }))}</h4>` + itemList(d.sources.failed);
            if (d.details && d.details.error) h += `<p class="lv-muted">${esc(AT('items_error'))}</p>`;
            else if (d.details && d.details.total > 0) {
                h += `<h4>${esc(AT('items_failed', { n: d.details.total }))}</h4>` + itemList(d.details.items);
                if (d.details.total > d.details.items.length) h += `<p class="lv-muted">${esc(AT('more', { n: d.details.total - d.details.items.length }))}</p>`;
            }
            if (log.exists) {
                h += `<h4>${esc(AT('groups_heading'))}</h4><p class="lv-muted">${esc(AT('groups_hint'))}</p>`;
                if (!log.groups.length) h += `<p>${esc(AT('groups_none'))}</p>`;
                h += log.groups.map((g, i) => `<div class="lv-group">
                        <div class="lv-group-head"><span class="lv-level ${esc(g.level)}">${esc(LT('line_' + g.level))}</span>
                            <strong>${esc(AT(g.count === 1 ? 'times_one' : 'times', { n: g.count }))}</strong>
                            <span class="lv-muted">${esc(AT('first_last', { first: lineTime(g.first), last: lineTime(g.last) }))}</span></div>
                        <div class="lv-group-msg">${esc(g.example)}</div>
                        <div class="lv-group-actions"><button type="button" class="lv-mini" data-show="${i}" title="${esc(AT('show_title'))}">${esc(AT('show'))}</button>
                            ${d.can_write ? `<button type="button" class="lv-mini" data-write="${i}" title="${esc(AT('write_title'))}">${esc(AT('write'))}</button>` : ''}</div>
                    </div>`).join('');
                if (log.groups_total > log.groups.length) h += `<p class="lv-muted">${esc(AT('groups_more', { n: log.groups_total - log.groups.length }))}</p>`;
            }
            h += `<h4>${esc(AT('ask_heading'))}</h4>`;
            h += d.ask_ready
                ? `<div class="lv-ask"><textarea id="lvQuestion" maxlength="1000" placeholder="${esc(AT('ask_placeholder'))}" aria-label="${esc(AT('ask_heading'))}"></textarea>
                       <div class="lv-group-actions"><button type="button" class="refresh-btn" id="lvAsk">${esc(AT('ask'))}</button></div>
                       <p class="lv-muted">${esc(AT('ask_note'))}</p><div id="lvAnswer" aria-live="polite"></div></div>`
                : `<p class="lv-muted">${esc(AT('not_ready'))}</p>`;
            aside.innerHTML = h;
        }

        /** Show: the log filtered to one group - its level, and the longest stretch of its words with no name or number in it. */
        function showGroup(g) {
            const parts = g.example.split(/[0-9"'@\/\\:=<>()\[\]{}]+/).map(x => x.trim()).filter(Boolean).sort((a, b) => b.length - a.length);
            search.value = parts.length ? parts[0] : g.example;
            level.value = g.level === 'error' ? 'error' : 'problems';
            draw();
        }

        /** Write: a Knowledge article drafted from one group, handed over through this browser (never the URL - log text stays off the address bar and out of server logs). */
        function writeArticle(g) {
            const job = problems.run.job_name;
            const section = (head, hint) => `<h2>${esc(AT(head))}</h2><p><em>${esc(AT(hint))}</em></p>`;
            const html = `<h2>${esc(AT('draft_error'))}</h2><pre>${esc(g.example)}</pre>`
                + `<p>${esc(AT('draft_where', { job: job, run: problems.run.id, n: g.count }))}</p>`
                + section('draft_means', 'draft_means_hint') + section('draft_worry', 'draft_worry_hint') + section('draft_do', 'draft_do_hint');
            try {
                localStorage.setItem('freeitsm.kbDraft', JSON.stringify({ title: (job + ': ' + g.example).slice(0, 180), html: html, tags: [AT('draft_tag')], ts: Date.now() }));
            } catch (e) { /* private mode: Knowledge opens an empty article */ }
            window.open(KB + '?draft=1', '_blank', 'noopener');
        }

        /** The AI's plain-text answer as paragraphs and bullet lists - every piece escaped. */
        function answerHtml(text) {
            const blocks = [];
            let list = null;
            for (const raw of String(text).split('\n')) {
                const l = raw.trim();
                const m = l.match(/^(?:[-*\u2022]|\d+[.)])\s+(.*)$/);
                if (m) { if (!list) { list = []; blocks.push(list); } list.push(m[1]); continue; }
                list = null;
                if (l) blocks.push(l);
            }
            return blocks.map(b => Array.isArray(b) ? `<ul>${b.map(x => `<li>${esc(x)}</li>`).join('')}</ul>` : `<p>${esc(b)}</p>`).join('');
        }

        async function askAi() {
            const btn = document.getElementById('lvAsk'), out = document.getElementById('lvAnswer');
            btn.disabled = true;
            out.innerHTML = `<p class="lv-muted">${esc(AT('asking'))}</p>`;
            try {
                const r = await fetch(ASK_API, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                                 body: JSON.stringify({ run: RUN, question: document.getElementById('lvQuestion').value }) });
                const d = await r.json();
                if (!d.success) { out.innerHTML = `<div class="lv-answer">${esc(d.error || AT('failed', { why: r.status }))}</div>`; return; }
                const arts = (d.articles || []).map(a => `<li><a href="${KB}?article=${encodeURIComponent(a.id)}" target="_blank" rel="noopener">#${esc(a.id)} ${esc(a.title)}</a></li>`).join('');
                out.innerHTML = `<div class="lv-answer">${answerHtml(d.answer)}${arts ? `<p class="lv-muted">${esc(AT('articles_used'))}</p><ul class="lv-list">${arts}</ul>` : ''}</div>`;
            } catch (e) {
                out.innerHTML = `<div class="lv-answer">${esc(AT('failed', { why: e.message }))}</div>`;
            } finally {
                btn.disabled = false;
            }
        }

        probBtn.addEventListener('click', () => {
            const on = probBtn.getAttribute('aria-pressed') !== 'true';
            probBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
            aside.hidden = !on;
            document.body.classList.toggle('lv-problems-open', on);
            if (on && !problems) loadProblems();
        });
        aside.addEventListener('click', (ev) => {
            const b = ev.target.closest('button');
            if (!b || !problems) return;
            if (b.id === 'lvAsk') return askAi();
            if (b.dataset.show !== undefined) return showGroup(problems.log.groups[+b.dataset.show]);
            if (b.dataset.write !== undefined) return writeArticle(problems.log.groups[+b.dataset.write]);
        });

        follow.addEventListener('click', () => setFollow(follow.getAttribute('aria-pressed') !== 'true'));
        search.addEventListener('input', draw);
        level.addEventListener('change', draw);

        // A run still going opens following; a finished one opens still.
        load().then(() => { if (run && run.outcome === 'running') setFollow(true); });
    })();
    </script>
    <script src="<?php echo $path_prefix; ?>assets/js/mobile.js?v=103"></script>
</body>
</html>
