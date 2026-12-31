<?php
/**
 * System - Browser extension (wiki Browser-Extension-Design; includes/extension_keys.php).
 *
 * Who may connect the Watchtower browser extension (anyone with Watchtower, only the analysts
 * ticked here - the default, as an administrator used to hand the keys out - or nobody), every
 * connected browser with a Remove button, and a banner while old shared keys from Software ->
 * Settings are still being used by the extension, with the date they stop.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
I18n::initFromSession();
Tz::init();

$current_page = 'browser-extension';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];
requireModuleAccess('system');
$h = fn(string $k, array $p = []) => htmlspecialchars(t('system.browser_extension.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.browser_extension.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }
        .bxe-container { height: calc(100vh - 48px); overflow-y: auto; }
        .bxe-banner { background: var(--warning-bg); border: 1px solid var(--warning-border); color: var(--warning-text); border-radius: var(--radius-lg, 8px); padding: 14px 18px; margin-bottom: 18px; font-size: var(--font-size-md, 13px); line-height: 1.6; }
        .bxe-banner strong { display: block; font-size: var(--font-size-lg, 14px); margin-bottom: var(--space-1, 4px); }
        .btn { display: inline-flex; align-items: center; gap: var(--space-2, 8px); padding: 10px var(--space-5, 20px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; }
        .btn-primary { background: var(--accent); color: var(--on-accent); }
        .btn-secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); padding: 6px 14px; }
        .btn:disabled { opacity: .55; cursor: progress; }
        .bxe-panel { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: var(--space-5, 20px); margin-bottom: 18px; }
        .bxe-panel h3 { margin: 0 0 var(--space-1, 4px); font-size: var(--font-size-md, 13px); text-transform: uppercase; letter-spacing: .5px; color: var(--text-dim); }
        .bxe-panel > p { margin: 0 0 14px; font-size: var(--font-size-md, 13px); color: var(--text-muted); line-height: 1.55; }
        .bxe-toggle { display: flex; align-items: flex-start; gap: 10px; margin-bottom: var(--space-3, 12px); }
        .bxe-toggle input { margin-top: 3px; }
        .bxe-toggle-label { font-size: var(--font-size-lg, 14px); font-weight: 600; color: var(--text); }
        .bxe-hint { display: block; font-size: var(--font-size-md, 13px); color: var(--text-muted); line-height: 1.5; margin-top: 3px; }
        .bxe-bar { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2, 8px); margin-bottom: 10px; }
        .bxe-filter { flex: 1 1 220px; min-width: 0; padding: 7px 10px; font-size: var(--font-size-md, 13px); border: 1px solid var(--border); border-radius: var(--radius-md, 6px); background: var(--surface); color: var(--text); }
        .bxe-count { font-size: var(--font-size-md, 13px); color: var(--text-muted); margin-left: auto; }
        .bxe-list { max-height: 340px; overflow-y: auto; border: 1px solid var(--border-soft); border-radius: var(--radius-md, 6px); }
        .bxe-row { display: flex; align-items: center; gap: 10px; padding: var(--space-2, 8px) var(--space-3, 12px); border-bottom: 1px solid var(--border-soft); cursor: pointer; font-size: var(--font-size-lg, 14px); color: var(--text); }
        .bxe-row:last-child { border-bottom: none; }
        .bxe-row:hover { background: var(--surface-hover); }
        .bxe-user { color: var(--text-faint); font-size: var(--font-size-sm, 12px); }
        .bxe-note { margin-left: auto; color: var(--text-muted); font-size: var(--font-size-sm, 12px); white-space: nowrap; }
        .bxe-saved { font-size: var(--font-size-md, 13px); color: var(--success-text); margin-left: var(--space-3, 12px); }
        .bxe-off { opacity: .55; pointer-events: none; }
        .bxe-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .bxe-table th, .bxe-table td { text-align: left; padding: 6px var(--space-2, 8px); border-bottom: 1px solid var(--border-soft); }
        .bxe-table th { color: var(--text-muted); font-weight: 600; }
        .bxe-empty { color: var(--text-muted); font-size: var(--font-size-md, 13px); }
        .bxe-wrap { overflow-x: auto; }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="system" data-mobile-page="browser-extension">
    <?php include '../includes/header.php'; ?>

    <div class="bxe-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $h('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $h('intro'); ?></p>
        </div></div>

        <div class="bxe-banner" id="bxeLegacy" style="display:none;"></div>

        <div class="bxe-panel">
            <h3 id="who"><?php echo $h('policy_heading'); ?></h3>
            <p><?php echo $h('policy_hint'); ?></p>
            <label class="bxe-toggle"><input type="radio" name="bxePolicy" value="allowed"><span><span class="bxe-toggle-label"><?php echo $h('policy_allowed'); ?></span><span class="bxe-hint"><?php echo $h('policy_allowed_hint'); ?></span></span></label>
            <label class="bxe-toggle"><input type="radio" name="bxePolicy" value="anyone"><span><span class="bxe-toggle-label"><?php echo $h('policy_anyone'); ?></span><span class="bxe-hint"><?php echo $h('policy_anyone_hint'); ?></span></span></label>
            <label class="bxe-toggle"><input type="radio" name="bxePolicy" value="nobody"><span><span class="bxe-toggle-label"><?php echo $h('policy_nobody'); ?></span><span class="bxe-hint"><?php echo $h('policy_nobody_hint'); ?></span></span></label>
        </div>

        <div class="bxe-panel" id="bxeWho">
            <h3 id="allowed"><?php echo $h('allowed_heading'); ?></h3>
            <p><?php echo $h('allowed_hint'); ?></p>
            <div class="bxe-bar">
                <button type="button" class="btn btn-secondary" id="bxeAll"><?php echo $h('all'); ?></button>
                <button type="button" class="btn btn-secondary" id="bxeNone"><?php echo $h('none'); ?></button>
                <input type="search" class="bxe-filter" id="bxeFilter" placeholder="<?php echo $h('filter'); ?>" aria-label="<?php echo $h('filter'); ?>">
                <span class="bxe-count" id="bxeCount"></span>
            </div>
            <div class="bxe-list" id="bxeList"></div>
        </div>

        <div style="margin:0 0 26px;">
            <button class="btn btn-primary" id="bxeSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            <span class="bxe-saved" id="bxeSaved" style="display:none;"><?php echo $h('saved'); ?></span>
        </div>

        <div class="bxe-panel">
            <h3 id="connected"><?php echo $h('connected_heading'); ?></h3>
            <p><?php echo $h('connected_hint'); ?></p>
            <div class="bxe-wrap" id="bxeKeys"></div>
        </div>
    </div>
    <script>
    (function () {
        const API = '../../api/system/browser_extension.php';
        const tt = (k, p) => t('system.browser_extension.' + k, p);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const when = v => { if (!v) return tt('never'); const d = window.parseUTCDate ? parseUTCDate(v) : null; return d && window.fmtDateTime ? fmtDateTime(d) : v; };
        const day = v => { const d = v && window.parseUTCDate ? parseUTCDate(v + ' 00:00:00') : null; return d && window.fmtDate ? fmtDate(d) : (v || ''); };
        let analysts = [];
        function policy() { return (document.querySelector('input[name=bxePolicy]:checked') || {}).value || 'allowed'; }
        function syncPolicy() { document.getElementById('bxeWho').classList.toggle('bxe-off', policy() !== 'allowed'); }
        function renderList() {
            const q = document.getElementById('bxeFilter').value.trim().toLowerCase();
            const rows = analysts.filter(a => !q || (a.name + ' ' + a.username).toLowerCase().includes(q));
            document.getElementById('bxeList').innerHTML = rows.map(a =>
                '<label class="bxe-row"><input type="checkbox" data-id="' + a.id + '"' + (a.on ? ' checked' : '') + '> ' + esc(a.name)
                + ' <span class="bxe-user">' + esc(a.username) + '</span>'
                + (a.watchtower ? '' : '<span class="bxe-note">' + esc(tt('no_watchtower')) + '</span>') + '</label>').join('');
            document.getElementById('bxeCount').textContent = tt('count', { n: analysts.filter(a => a.on).length });
        }
        function renderKeys(keys) {
            const box = document.getElementById('bxeKeys');
            if (!keys.length) { box.innerHTML = '<p class="bxe-empty">' + esc(tt('connected_none')) + '</p>'; return; }
            box.innerHTML = '<table class="bxe-table"><thead><tr><th>' + esc(tt('col_who')) + '</th><th>' + esc(tt('col_browser')) + '</th><th>' + esc(tt('col_connected')) + '</th><th>' + esc(tt('col_last_used')) + '</th><th></th></tr></thead><tbody>'
                + keys.map(k => '<tr><td>' + esc(k.analyst || '?') + '</td><td>' + esc(k.label) + ' <span class="bxe-user">…' + esc(k.hint || '') + '</span></td><td>' + esc(when(k.created))
                    + '</td><td>' + esc(when(k.last_used)) + '</td><td><button type="button" class="btn btn-secondary" data-revoke="' + k.id + '">' + esc(tt('remove')) + '</button></td></tr>').join('')
                + '</tbody></table>';
        }
        function renderLegacy(l) {
            const b = document.getElementById('bxeLegacy');
            if (!l || !l.count) { b.style.display = 'none'; return; }
            b.innerHTML = '<strong>' + esc(tt('legacy_title', { n: l.count })) + '</strong>' + esc(tt('legacy_body', { date: day(l.until), last: when(l.last_used) }));
            b.style.display = '';
        }
        function apply(d) {
            if (!d.success) {
                document.querySelector('.bxe-container').insertAdjacentHTML('afterbegin', '<div class="bxe-banner">' + esc(d.error || '') + '</div>');
                return;
            }
            document.querySelectorAll('input[name=bxePolicy]').forEach(r => r.checked = r.value === d.policy);
            analysts = d.analysts;
            renderList();
            renderKeys(d.keys || []);
            renderLegacy(d.legacy);
            syncPolicy();
        }
        async function post(body) {
            const d = await (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();
            if (!d.success) { alert(d.error || tt('save_failed')); return null; }
            apply(d);
            return d;
        }
        document.querySelectorAll('input[name=bxePolicy]').forEach(r => r.addEventListener('change', syncPolicy));
        document.getElementById('bxeList').addEventListener('change', e => {
            const cb = e.target.closest('input[data-id]'); if (!cb) return;
            const a = analysts.find(x => x.id === Number(cb.dataset.id)); if (a) a.on = cb.checked;
            document.getElementById('bxeCount').textContent = tt('count', { n: analysts.filter(x => x.on).length });
        });
        document.getElementById('bxeFilter').addEventListener('input', renderList);
        document.getElementById('bxeAll').addEventListener('click', () => { analysts.forEach(a => a.on = true); renderList(); });
        document.getElementById('bxeNone').addEventListener('click', () => { analysts.forEach(a => a.on = false); renderList(); });
        document.getElementById('bxeKeys').addEventListener('click', async e => {
            const b = e.target.closest('button[data-revoke]'); if (!b) return;
            if (!confirm(tt('remove_confirm'))) return;
            b.disabled = true;
            await post({ action: 'revoke', id: Number(b.dataset.revoke) });
        });
        document.getElementById('bxeSave').addEventListener('click', async () => {
            const btn = document.getElementById('bxeSave'); btn.disabled = true;
            try {
                if (await post({ action: 'save', policy: policy(), analysts: analysts.filter(a => a.on).map(a => a.id) })) {
                    const s = document.getElementById('bxeSaved'); s.style.display = ''; setTimeout(() => { s.style.display = 'none'; }, 2500);
                }
            } finally { btn.disabled = false; }
        });
        fetch(API).then(r => r.json()).then(apply);
    })();
    </script>
    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
