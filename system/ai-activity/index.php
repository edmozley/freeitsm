<?php
/**
 * System - AI activity (includes/ai_activity.php; Enterprise readiness roadmap item 4,
 * decided with Ed 21 Dec 2026).
 *
 * Every call FreeITSM made to an AI provider: which feature, provider and model, for whom,
 * about which record, from which page, how many tokens, how long, and whether it worked.
 * Metadata only, always. Prompts and responses are kept only when "Keep prompts and
 * responses" is switched on (off by default), and only the analysts named below may read
 * them - being an administrator is not enough, and each reading is logged.
 *
 * Settings and data load from api/system/ai_activity.php.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
require_once '../../includes/ai_activity.php';
I18n::initFromSession();
Tz::init();

$current_page = 'ai-activity';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];
requireModuleAccess('system');

$h = fn(string $k, array $p = []) => htmlspecialchars(t('system.ai_activity.' . $k, $p));
$ready = false;
try { $ready = aiActivityReady(connectToDatabase()); } catch (Throwable $e) { error_log('[system/ai-activity] ' . $e->getMessage()); }
$fileDir = aiActivityFileDir();
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.ai_activity.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }
        .aia-container { height: calc(100vh - 48px); overflow-y: auto; }
        .aia-note { background: var(--info-bg, var(--surface-hover)); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px) var(--space-4, 16px); margin-bottom: var(--space-4, 16px); font-size: var(--font-size-md, 13px); line-height: 1.6; color: var(--text); }
        .aia-panel { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: var(--space-4, 16px); margin-bottom: var(--space-4, 16px); }
        .aia-panel h2 { font-size: var(--font-size-lg, 14px); margin: 0 0 var(--space-3, 12px); color: var(--text); }
        .aia-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: var(--space-4, 16px); }
        .aia-field label { display: block; font-weight: 600; font-size: var(--font-size-md, 13px); margin-bottom: var(--space-1, 4px); color: var(--text); }
        .aia-field select, .aia-filters select, .aia-filters input { padding: var(--space-1, 4px) var(--space-2, 8px); border: 1px solid var(--border); border-radius: var(--radius-md, 6px); background: var(--surface); color: var(--text); font-size: var(--font-size-md, 13px); }
        .aia-hint { font-size: var(--font-size-sm, 12px); color: var(--text-muted); margin-top: var(--space-1, 4px); line-height: 1.5; }
        .aia-warn { background: var(--warning-bg); border: 1px solid var(--warning-border); color: var(--warning-text); border-radius: var(--radius-md, 6px); padding: var(--space-2, 8px) var(--space-3, 12px); font-size: var(--font-size-sm, 12px); margin-top: var(--space-2, 8px); }
        .aia-readers { max-height: 220px; overflow-y: auto; border: 1px solid var(--border-soft); border-radius: var(--radius-md, 6px); padding: var(--space-1, 4px) var(--space-2, 8px); margin-top: var(--space-2, 8px); }
        .aia-readers label { display: flex; gap: var(--space-2, 8px); align-items: center; font-weight: 400; padding: var(--space-1, 4px) 0; font-size: var(--font-size-md, 13px); }
        .aia-path { font-family: var(--font-mono, monospace); font-size: var(--font-size-sm, 12px); word-break: break-all; }
        .btn { display: inline-flex; align-items: center; gap: var(--space-2, 8px); padding: var(--space-2, 8px) var(--space-4, 16px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; text-decoration: none; }
        .btn-primary { background: var(--accent); color: var(--on-accent); }
        .btn-secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); }
        .btn:disabled { opacity: .55; cursor: progress; }
        .aia-actions { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); align-items: center; margin-top: var(--space-4, 16px); }
        .aia-saved { color: var(--success-text); font-size: var(--font-size-md, 13px); }
        .aia-stats { display: flex; flex-wrap: wrap; gap: var(--space-3, 12px); margin-bottom: var(--space-3, 12px); }
        .aia-stat { background: var(--surface-hover); border-radius: var(--radius-md, 6px); padding: var(--space-2, 8px) var(--space-3, 12px); min-width: 120px; }
        .aia-stat b { display: block; font-size: var(--font-size-xl, 16px); color: var(--text); }
        .aia-stat span { font-size: var(--font-size-sm, 12px); color: var(--text-muted); }
        .aia-filters { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); align-items: center; margin-bottom: var(--space-3, 12px); }
        .aia-table-wrap { overflow-x: auto; }
        .aia-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .aia-table th, .aia-table td { text-align: left; padding: var(--space-2, 8px); border-bottom: 1px solid var(--border-soft); vertical-align: top; }
        .aia-table th { color: var(--text-muted); font-weight: 600; white-space: nowrap; }
        .aia-muted { color: var(--text-muted); font-size: var(--font-size-sm, 12px); }
        .aia-err { color: var(--danger-text); }
        .aia-ok { color: var(--success-text); }
        .aia-pager { display: flex; gap: var(--space-2, 8px); align-items: center; margin-top: var(--space-3, 12px); font-size: var(--font-size-md, 13px); color: var(--text-muted); }
        .aia-text { white-space: pre-wrap; font-family: var(--font-mono, monospace); font-size: var(--font-size-sm, 12px); background: var(--surface-hover); border-radius: var(--radius-md, 6px); padding: var(--space-3, 12px); max-height: 260px; overflow-y: auto; color: var(--text); }
        .aia-text-label { font-weight: 600; margin: var(--space-3, 12px) 0 var(--space-1, 4px); color: var(--text); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=222">
</head>
<body data-mobile-module="system" data-mobile-page="ai-activity">
    <?php include '../includes/header.php'; ?>

    <div class="aia-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $h('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $h('intro'); ?></p>
        </div></div>

        <?php if (!$ready): ?>
            <p class="aia-err"><?php echo $h('not_ready'); ?></p>
        <?php else: ?>
        <div class="aia-note"><?php echo $h('what_recorded'); ?></div>

        <div class="aia-panel" id="activity">
            <h2><?php echo $h('log_heading'); ?></h2>
            <div class="aia-stats">
                <div class="aia-stat"><b id="aiaCalls">-</b><span><?php echo $h('stat_calls'); ?></span></div>
                <div class="aia-stat"><b id="aiaErrors">-</b><span><?php echo $h('stat_errors'); ?></span></div>
                <div class="aia-stat"><b id="aiaTokIn">-</b><span><?php echo $h('stat_tokens_in'); ?></span></div>
                <div class="aia-stat"><b id="aiaTokOut">-</b><span><?php echo $h('stat_tokens_out'); ?></span></div>
            </div>
            <div class="aia-filters">
                <select id="aiaFeature" aria-label="<?php echo $h('col_feature'); ?>"><option value=""><?php echo $h('all_features'); ?></option></select>
                <select id="aiaActor" aria-label="<?php echo $h('col_who'); ?>"><option value=""><?php echo $h('all_people'); ?></option><option value="system"><?php echo $h('who_system'); ?></option></select>
                <select id="aiaOutcome" aria-label="<?php echo $h('col_outcome'); ?>">
                    <option value=""><?php echo $h('all_outcomes'); ?></option>
                    <option value="ok"><?php echo $h('outcome_ok'); ?></option>
                    <option value="error"><?php echo $h('outcome_error'); ?></option>
                </select>
                <select id="aiaKind" aria-label="<?php echo $h('col_kind'); ?>">
                    <option value=""><?php echo $h('all_kinds'); ?></option>
                    <?php foreach (['chat', 'tools', 'stream', 'embedding', 'voice'] as $k): ?><option value="<?php echo $k; ?>"><?php echo $h('kind_' . $k); ?></option><?php endforeach; ?>
                </select>
                <label class="aia-muted" for="aiaFrom"><?php echo $h('from'); ?></label><input type="date" id="aiaFrom">
                <label class="aia-muted" for="aiaTo"><?php echo $h('to'); ?></label><input type="date" id="aiaTo">
                <a class="btn btn-secondary" id="aiaExport" href="#"><?php echo $h('export'); ?></a>
            </div>
            <div class="aia-table-wrap">
                <table class="aia-table">
                    <thead><tr>
                        <th><?php echo $h('col_when'); ?></th><th><?php echo $h('col_feature'); ?></th><th><?php echo $h('col_who'); ?></th>
                        <th><?php echo $h('col_model'); ?></th><th><?php echo $h('col_tokens'); ?></th><th><?php echo $h('col_duration'); ?></th>
                        <th><?php echo $h('col_outcome'); ?></th><th><?php echo $h('col_where'); ?></th><th></th>
                    </tr></thead>
                    <tbody id="aiaRows"><tr><td colspan="9" class="aia-muted"><?php echo htmlspecialchars(t('common.loading')); ?></td></tr></tbody>
                </table>
            </div>
            <div class="aia-pager"><button class="btn btn-secondary" id="aiaPrev"><?php echo $h('previous'); ?></button><span id="aiaPage"></span><button class="btn btn-secondary" id="aiaNext"><?php echo $h('next'); ?></button></div>
        </div>

        <div class="aia-panel" id="settings">
            <h2><?php echo $h('settings_heading'); ?></h2>
            <div class="aia-grid">
                <div class="aia-field">
                    <label for="aiaKeep"><?php echo $h('keep_label'); ?></label>
                    <select id="aiaKeep"></select>
                    <div class="aia-hint"><?php echo $h('keep_hint'); ?></div>
                </div>
                <div class="aia-field">
                    <label for="aiaTextDays"><?php echo $h('text_label'); ?></label>
                    <select id="aiaTextDays"></select>
                    <div class="aia-hint"><?php echo $h('text_hint'); ?></div>
                    <div class="aia-warn" id="aiaTextWarn" hidden><?php echo $h('text_warn'); ?></div>
                </div>
                <div class="aia-field">
                    <label><?php echo $h('readers_label'); ?></label>
                    <div class="aia-hint"><?php echo $h('readers_hint'); ?></div>
                    <div class="aia-readers" id="aiaReaders"></div>
                </div>
                <div class="aia-field">
                    <label><input type="checkbox" id="aiaFile"> <?php echo $h('file_label'); ?></label>
                    <div class="aia-hint"><?php echo $h('file_hint'); ?></div>
                    <div class="aia-hint aia-path"><?php echo htmlspecialchars(str_replace(["/", "\\"], DIRECTORY_SEPARATOR, $fileDir . "/ai-activity-YYYY-MM-DD.jsonl")); ?></div>
                </div>
            </div>
            <div class="aia-actions">
                <button class="btn btn-primary" id="aiaSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
                <span class="aia-saved" id="aiaSaved" hidden></span>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div class="modal" id="aiaModal" role="dialog" aria-modal="true" aria-labelledby="aiaModalTitle">
        <div class="sys-modal sys-modal-wide" role="document">
            <div class="sys-modal-head" id="aiaModalTitle"><?php echo $h('text_title'); ?></div>
            <div class="sys-modal-body">
                <div class="aia-hint"><?php echo $h('text_logged'); ?></div>
                <div class="aia-text-label"><?php echo $h('prompt'); ?></div><div class="aia-text" id="aiaPrompt"></div>
                <div class="aia-text-label"><?php echo $h('response'); ?></div><div class="aia-text" id="aiaResponse"></div>
            </div>
            <div class="sys-modal-foot"><button type="button" class="btn btn-secondary" id="aiaClose"><?php echo htmlspecialchars(t('common.close')); ?></button></div>
        </div>
    </div>

    <?php if ($ready): ?>
    <script>
    (function () {
        const API = '../../api/system/ai_activity.php';
        const $ = id => document.getElementById(id);
        const T = (k, p) => t('system.ai_activity.' + k, p);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const num = n => n == null ? '-' : Number(n).toLocaleString();
        let page = 1, total = 0, perPage = 50, canRead = false, filtersLoaded = false;

        function query(extra) {
            const q = new URLSearchParams({ feature: $('aiaFeature').value, actor: $('aiaActor').value, outcome: $('aiaOutcome').value,
                kind: $('aiaKind').value, from: $('aiaFrom').value, to: $('aiaTo').value });
            Object.entries(extra || {}).forEach(([k, v]) => q.set(k, v));
            return q.toString();
        }

        async function load() {
            const d = await (await fetch(API + '?' + query({ action: 'list', page }))).json();
            if (!d.success) { $('aiaRows').innerHTML = '<tr><td colspan="9" class="aia-err">' + esc(d.error || T('failed')) + '</td></tr>'; return; }
            total = d.total; perPage = d.per_page; canRead = d.can_read_text;
            $('aiaCalls').textContent = num(d.total); $('aiaErrors').textContent = num(d.errors);
            $('aiaTokIn').textContent = num(d.tokens_in); $('aiaTokOut').textContent = num(d.tokens_out);
            if (!filtersLoaded) {
                d.features.forEach(f => $('aiaFeature').insertAdjacentHTML('beforeend', '<option value="' + esc(f.ns) + '">' + esc(f.label) + '</option>'));
                d.actors.forEach(a => $('aiaActor').insertAdjacentHTML('beforeend', '<option value="' + esc(a.value) + '">' + esc(a.label) + '</option>'));
                filtersLoaded = true;
            }
            $('aiaRows').innerHTML = d.rows.length ? d.rows.map(r => {
                let when = r.when;
                try { when = (window.fmtDateTime && window.parseUTCDate) ? (window.fmtDateTime(window.parseUTCDate(r.when)) || r.when) : r.when; } catch (e) { /* show as stored */ }
                const who = r.actor_type === 'system' ? T('who_system') : (r.who + (r.actor_type === 'portal' ? ' (' + T('who_portal') + ')' : r.actor_type === 'api_key' ? ' (' + T('who_key') + ')' : ''));
                const tokens = r.kind === 'embedding' ? T('texts', { n: num(r.items) }) : (r.tokens_in == null ? '-' : num(r.tokens_in) + ' / ' + num(r.tokens_out));
                const outcome = r.outcome === 'ok' ? '<span class="aia-ok">' + esc(T('outcome_ok')) + '</span>' : '<span class="aia-err" title="' + esc(r.error || '') + '">' + esc(T('outcome_error')) + '</span><div class="aia-muted">' + esc((r.error || '').slice(0, 120)) + '</div>';
                const where = (r.record_type ? esc(r.record_type + ' #' + r.record_id) + '<br>' : '') + '<span class="aia-muted">' + esc(r.endpoint || '') + '</span>';
                const view = (r.has_text && canRead) ? '<button class="btn btn-secondary" data-text="' + r.id + '">' + esc(T('view')) + '</button>' : '';
                return '<tr><td>' + esc(when) + '</td><td>' + esc(r.feature_label) + '<div class="aia-muted">' + esc(T('kind_' + r.kind)) + '</div></td><td>' + esc(who) + '</td>'
                    + '<td>' + esc(r.provider) + '<div class="aia-muted">' + esc(r.model) + '</div></td><td>' + tokens + '</td><td>' + (r.duration_ms == null ? '-' : esc((r.duration_ms / 1000).toFixed(1) + ' s')) + '</td>'
                    + '<td>' + outcome + '</td><td>' + where + '</td><td>' + view + '</td></tr>';
            }).join('') : '<tr><td colspan="9" class="aia-muted">' + esc(T('empty')) + '</td></tr>';
            const pages = Math.max(1, Math.ceil(total / perPage));
            $('aiaPage').textContent = T('page', { n: page, of: pages });
            $('aiaPrev').disabled = page <= 1; $('aiaNext').disabled = page >= pages;
            $('aiaExport').href = API + '?' + query({ action: 'export' });
        }

        async function loadSettings() {
            const d = await (await fetch(API + '?action=settings')).json();
            if (!d.success) return;
            $('aiaKeep').innerHTML = d.keep_choices.map(n => '<option value="' + n + '"' + (n === d.keep_days ? ' selected' : '') + '>' + esc(n === 0 ? T('forever') : T('days', { n })) + '</option>').join('');
            $('aiaTextDays').innerHTML = d.text_choices.map(n => '<option value="' + n + '"' + (n === d.text_days ? ' selected' : '') + '>' + esc(n === 0 ? T('text_off') : T('text_days', { n })) + '</option>').join('');
            $('aiaReaders').innerHTML = d.analysts.map(a => '<label><input type="checkbox" value="' + a.id + '"' + (a.on ? ' checked' : '') + '> ' + esc(a.name) + ' <span class="aia-muted">' + esc(a.username) + '</span></label>').join('');
            $('aiaFile').checked = d.file;
            $('aiaTextWarn').hidden = d.text_days === 0;
        }

        ['aiaFeature', 'aiaActor', 'aiaOutcome', 'aiaKind', 'aiaFrom', 'aiaTo'].forEach(id => $(id).addEventListener('change', () => { page = 1; load(); }));
        $('aiaPrev').addEventListener('click', () => { if (page > 1) { page--; load(); } });
        $('aiaNext').addEventListener('click', () => { page++; load(); });
        $('aiaTextDays').addEventListener('change', () => { $('aiaTextWarn').hidden = $('aiaTextDays').value === '0'; });

        $('aiaSave').addEventListener('click', async () => {
            const body = { action: 'save_settings', keep_days: Number($('aiaKeep').value), text_days: Number($('aiaTextDays').value), file: $('aiaFile').checked,
                readers: Array.from(document.querySelectorAll('#aiaReaders input:checked')).map(c => Number(c.value)) };
            $('aiaSave').disabled = true;
            try {
                const d = await (await fetch(API + '?action=save_settings', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();
                if (!d.success) { alert(d.error || T('failed')); return; }
                $('aiaSaved').textContent = T('saved'); $('aiaSaved').hidden = false;
                setTimeout(() => { $('aiaSaved').hidden = true; }, 3000);
                load();
            } catch (e) { alert(T('failed')); } finally { $('aiaSave').disabled = false; }
        });

        const closeModal = () => $('aiaModal').classList.remove('active');
        $('aiaClose').addEventListener('click', closeModal);
        $('aiaModal').addEventListener('mousedown', e => { if (e.target === $('aiaModal')) closeModal(); });
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('aiaModal').classList.contains('active')) closeModal(); });
        $('aiaRows').addEventListener('click', async e => {
            const b = e.target.closest('[data-text]');
            if (!b) return;
            const d = await (await fetch(API + '?action=text&id=' + encodeURIComponent(b.dataset.text))).json();
            if (!d.success) { alert(d.error || T('failed')); return; }
            $('aiaPrompt').textContent = d.prompt || ''; $('aiaResponse').textContent = d.response || '';
            $('aiaModal').classList.add('active');
        });

        load(); loadSettings();
    })();
    </script>
    <?php endif; ?>
    <script src="../../assets/js/mobile.js?v=106"></script>
</body>
</html>
