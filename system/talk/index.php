<?php
/**
 * System - Talk (voice assistant stage 2, Ed's idea; wiki Voice-Assistant-Design).
 *
 * The install-wide switch, who has it (per analyst - nobody until an admin ticks them, as the
 * help assistant), whether the Speak button is offered, the daily limit, its own AI, and the
 * record of which tickets' text Talk and MCP keys have read for an AI. It opens by saying what
 * leaves the server - the honest cost of the feature - before anything is switched on.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/ai_settings_panel.php';
I18n::initFromSession();
Tz::init();

$current_page = 'talk';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . $path_prefix . 'auth/login.php');
    exit;
}
requireModuleAccess('system');
$h = fn(string $k, array $p = []) => htmlspecialchars(t('system.talk.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.talk.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }
        .tka-container { height: calc(100vh - 48px); overflow-y: auto; }
        .tka-leaves { background: var(--warning-bg); border: 1px solid var(--warning-border); color: var(--warning-text); border-radius: var(--radius-lg, 8px); padding: 14px 18px; margin-bottom: 18px; font-size: var(--font-size-md, 13px); line-height: 1.6; }
        .tka-leaves strong { display: block; font-size: var(--font-size-lg, 14px); margin-bottom: var(--space-1, 4px); }
        .tka-leaves ul { margin: 6px 0 0; padding-left: var(--space-5, 20px); }
        .btn { display: inline-flex; align-items: center; gap: var(--space-2, 8px); padding: 10px var(--space-5, 20px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; }
        .btn-primary { background: var(--accent); color: var(--on-accent); }
        .btn-secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); padding: 6px 14px; }
        .btn:disabled { opacity: .55; cursor: progress; }
        .tka-panel { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: var(--space-5, 20px); margin-bottom: 18px; }
        .tka-panel h3 { margin: 0 0 var(--space-1, 4px); font-size: var(--font-size-md, 13px); text-transform: uppercase; letter-spacing: .5px; color: var(--text-dim); }
        .tka-panel > p { margin: 0 0 14px; font-size: var(--font-size-md, 13px); color: var(--text-muted); line-height: 1.55; }
        .tka-toggle { display: flex; align-items: flex-start; gap: 10px; margin-bottom: var(--space-3, 12px); }
        .tka-toggle input { margin-top: 3px; }
        .tka-toggle-label { font-size: var(--font-size-lg, 14px); font-weight: 600; color: var(--text); }
        .tka-hint { display: block; font-size: var(--font-size-md, 13px); color: var(--text-muted); line-height: 1.5; margin-top: 3px; }
        .tka-field { display: flex; flex-direction: column; gap: var(--space-1, 4px); max-width: 360px; margin-top: 6px; }
        .tka-field label { font-size: var(--font-size-md, 13px); font-weight: 600; color: var(--text); }
        .tka-field input, .tka-field select, .tka-filter { padding: 7px 10px; font-size: var(--font-size-md, 13px); border: 1px solid var(--border); border-radius: var(--radius-md, 6px); background: var(--surface); color: var(--text); }
        .tka-bar { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2, 8px); margin-bottom: 10px; }
        .tka-filter { flex: 1 1 220px; min-width: 0; }
        .tka-count { font-size: var(--font-size-md, 13px); color: var(--text-muted); margin-left: auto; }
        .tka-list { max-height: 340px; overflow-y: auto; border: 1px solid var(--border-soft); border-radius: var(--radius-md, 6px); }
        .tka-row { display: flex; align-items: center; gap: 10px; padding: var(--space-2, 8px) var(--space-3, 12px); border-bottom: 1px solid var(--border-soft); cursor: pointer; font-size: var(--font-size-lg, 14px); color: var(--text); }
        .tka-row:last-child { border-bottom: none; }
        .tka-row:hover { background: var(--surface-hover); }
        .tka-user { color: var(--text-faint); font-size: var(--font-size-sm, 12px); }
        .tka-use { margin-left: auto; color: var(--text-muted); font-size: var(--font-size-sm, 12px); white-space: nowrap; }
        .tka-saved { font-size: var(--font-size-md, 13px); color: var(--success-text); margin-left: var(--space-3, 12px); }
        .tka-off { opacity: .55; }
        .tka-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .tka-table th, .tka-table td { text-align: left; padding: 6px var(--space-2, 8px); border-bottom: 1px solid var(--border-soft); }
        .tka-table th { color: var(--text-muted); font-weight: 600; }
        .tka-empty { color: var(--text-muted); font-size: var(--font-size-md, 13px); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
</head>
<body data-mobile-module="system" data-mobile-page="talk">
    <?php include '../includes/header.php'; ?>

    <div class="tka-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $h('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $h('intro'); ?></p>
        </div></div>

        <div class="tka-leaves">
            <strong><?php echo $h('leaves_title'); ?></strong>
            <?php echo $h('leaves_body'); ?>
            <ul>
                <li><?php echo $h('leaves_ai'); ?></li>
                <li><?php echo $h('leaves_speech'); ?></li>
                <li><?php echo $h('leaves_live'); ?></li>
                <li><?php echo $h('leaves_kept'); ?></li>
                <li><?php echo $h('leaves_readonly'); ?></li>
            </ul>
        </div>

        <div class="tka-panel">
            <h3 id="switch"><?php echo $h('switch_heading'); ?></h3>
            <label class="tka-toggle">
                <input type="checkbox" id="tkaEnabled">
                <span><span class="tka-toggle-label"><?php echo $h('enable_label'); ?></span><span class="tka-hint"><?php echo $h('enable_hint'); ?></span></span>
            </label>
            <label class="tka-toggle">
                <input type="checkbox" id="tkaSpeech">
                <span><span class="tka-toggle-label"><?php echo $h('speech_label'); ?></span><span class="tka-hint"><?php echo $h('speech_hint'); ?></span></span>
            </label>
            <div class="tka-field">
                <label for="tkaLimit"><?php echo $h('limit_label'); ?></label>
                <input type="number" id="tkaLimit" min="1" max="10000">
                <span class="tka-hint"><?php echo $h('limit_hint'); ?></span>
            </div>
        </div>

        <?php /* Stage 2b: how Talk speaks - the browser's speech (any AI) or OpenAI live voice. */ ?>
        <div class="tka-panel">
            <h3 id="voice"><?php echo $h('voice_heading'); ?></h3>
            <p><?php echo $h('voice_hint'); ?></p>
            <label class="tka-toggle"><input type="radio" name="tkaMode" value="chain"><span><span class="tka-toggle-label"><?php echo $h('mode_chain'); ?></span><span class="tka-hint"><?php echo $h('mode_chain_hint'); ?></span></span></label>
            <label class="tka-toggle"><input type="radio" name="tkaMode" value="live"><span><span class="tka-toggle-label"><?php echo $h('mode_live'); ?></span><span class="tka-hint"><?php echo $h('mode_live_hint'); ?></span></span></label>
            <div id="tkaLiveBox">
                <div class="tka-field">
                    <label for="tkaLiveModel"><?php echo $h('live_model_label'); ?></label>
                    <select id="tkaLiveModel"></select>
                    <span class="tka-hint" id="tkaLiveModelHint"></span>
                </div>
                <div class="tka-field" id="tkaVoiceField">
                    <label for="tkaLiveVoice"><?php echo $h('live_voice_label'); ?></label>
                    <select id="tkaLiveVoice"></select>
                </div>
                <div class="tka-field">
                    <label for="tkaLiveMinutes"><?php echo $h('live_minutes_label'); ?></label>
                    <input type="number" id="tkaLiveMinutes" min="1" max="1440">
                    <span class="tka-hint"><?php echo $h('live_minutes_hint'); ?></span>
                </div>
            </div>
        </div>

        <div class="tka-panel" id="tkaWho">
            <h3 id="who"><?php echo $h('who_heading'); ?></h3>
            <p><?php echo $h('who_hint'); ?></p>
            <div class="tka-bar">
                <button type="button" class="btn btn-secondary" id="tkaAll"><?php echo $h('all'); ?></button>
                <button type="button" class="btn btn-secondary" id="tkaNone"><?php echo $h('none'); ?></button>
                <input type="search" class="tka-filter" id="tkaFilter" placeholder="<?php echo $h('filter'); ?>" aria-label="<?php echo $h('filter'); ?>">
                <span class="tka-count" id="tkaCount"></span>
            </div>
            <div class="tka-list" id="tkaList"></div>
        </div>

        <div style="margin:0 0 26px;">
            <button class="btn btn-primary" id="tkaSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            <span class="tka-saved" id="tkaSaved" style="display:none;"><?php echo $h('saved'); ?></span>
        </div>

        <div class="tka-panel">
            <h3 id="ai"><?php echo $h('ai_heading'); ?></h3>
            <p><?php echo $h('ai_hint'); ?></p>
            <?php /* Ed typed gpt-live-1.1 here (5 Dec 2026): live models are chosen under How Talk speaks. */ ?>
            <p class="tka-leaves" style="padding:10px 14px;"><?php echo $h('ai_not_live'); ?></p>
            <div data-sys-cap="shared AI provider/model/key form - its own 640px cap"><?php renderAiSettingsPanel('voice_ai'); ?></div>
        </div>

        <div class="tka-panel">
            <h3 id="reads"><?php echo $h('reads_heading'); ?></h3>
            <p><?php echo $h('reads_hint'); ?></p>
            <div id="tkaReads"></div>
        </div>
    </div>

    <script>
    (function () {
        const API = '../../api/system/talk.php';
        const tt = (k, p) => t('system.talk.' + k, p);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        let analysts = [];

        function renderList() {
            const q = document.getElementById('tkaFilter').value.trim().toLowerCase();
            const rows = analysts.filter(a => !q || (a.name + ' ' + a.username).toLowerCase().includes(q));
            document.getElementById('tkaList').innerHTML = rows.map(a =>
                '<label class="tka-row"><input type="checkbox" data-id="' + a.id + '"' + (a.on ? ' checked' : '') + '> ' + esc(a.name)
                + ' <span class="tka-user">' + esc(a.username) + '</span>'
                + '<span class="tka-use">' + esc(tt('usage', { today: a.today, month: a.last30 })) + (a.live_minutes30 ? ' · ' + esc(tt('usage_live', { n: a.live_minutes30 })) : '') + '</span></label>').join('');
            document.getElementById('tkaCount').textContent = tt('count', { n: analysts.filter(a => a.on).length });
        }
        function renderReads(reads) {
            const box = document.getElementById('tkaReads');
            if (!reads.length) { box.innerHTML = '<p class="tka-empty">' + esc(tt('reads_none')) + '</p>'; return; }
            box.innerHTML = '<table class="tka-table"><thead><tr><th>' + esc(tt('col_when')) + '</th><th>' + esc(tt('col_who')) + '</th><th>' + esc(tt('col_ticket')) + '</th><th>' + esc(tt('col_level')) + '</th></tr></thead><tbody>'
                + reads.map(r => {
                    const when = window.parseUTCDate ? parseUTCDate(r.when) : null;
                    const who = r.door === 'mcp' ? tt('door_mcp', { key: r.key_name || '?', name: r.analyst || '?' }) : tt('door_talk', { name: r.analyst || '?' });
                    return '<tr><td>' + esc(when && window.fmtDateTime ? fmtDateTime(when) : r.when) + '</td><td>' + esc(who) + '</td><td>' + esc(r.ticket || '-') + '</td><td>' + esc(tt('level_' + r.level)) + '</td></tr>';
                }).join('') + '</tbody></table>';
        }
        function apply(d) {
            if (!d.success) {
                document.querySelector('.tka-container').insertAdjacentHTML('afterbegin', '<div class="tka-leaves">' + esc(d.error || '') + '</div>');
                return;
            }
            document.getElementById('tkaEnabled').checked = d.enabled;
            document.getElementById('tkaSpeech').checked = d.speech_input;
            document.getElementById('tkaLimit').value = d.daily_limit;
            analysts = d.analysts;
            renderList();
            document.querySelectorAll('input[name=tkaMode]').forEach(r => r.checked = r.value === d.mode);
            document.getElementById('tkaLiveModel').innerHTML = d.live_models.map(m => '<option value="' + esc(m) + '"' + (m === d.live_model ? ' selected' : '') + '>' + esc(m) + '</option>').join('');
            document.getElementById('tkaLiveVoice').innerHTML = d.live_voices.map(v => '<option value="' + esc(v) + '"' + (v === d.live_voice ? ' selected' : '') + '>' + esc(v) + '</option>').join('');
            document.getElementById('tkaLiveMinutes').value = d.live_minutes;
            syncLive();
            renderReads(d.reads || []);
            document.getElementById('tkaWho').classList.toggle('tka-off', !d.enabled);
        }
        /* Live voice: the options only while it is chosen; the voice only for gpt-realtime
           (gpt-live uses its own); the hint says what "The AI it uses" means for each. */
        function syncLive() {
            const live = (document.querySelector('input[name=tkaMode]:checked') || {}).value === 'live';
            document.getElementById('tkaLiveBox').style.display = live ? '' : 'none';
            const m = document.getElementById('tkaLiveModel').value || '';
            const isLive = m.indexOf('gpt-live') === 0;
            document.getElementById('tkaVoiceField').style.display = isLive ? 'none' : '';
            document.getElementById('tkaLiveModelHint').textContent = tt(isLive ? 'live_model_live_hint' : 'live_model_realtime_hint');
        }
        document.querySelectorAll('input[name=tkaMode]').forEach(r => r.addEventListener('change', syncLive));
        document.getElementById('tkaLiveModel').addEventListener('change', syncLive);
        document.getElementById('tkaList').addEventListener('change', e => {
            const cb = e.target.closest('input[data-id]'); if (!cb) return;
            const a = analysts.find(x => x.id === Number(cb.dataset.id)); if (a) a.on = cb.checked;
            document.getElementById('tkaCount').textContent = tt('count', { n: analysts.filter(x => x.on).length });
        });
        document.getElementById('tkaFilter').addEventListener('input', renderList);
        document.getElementById('tkaAll').addEventListener('click', () => { analysts.forEach(a => a.on = true); renderList(); });
        document.getElementById('tkaNone').addEventListener('click', () => { analysts.forEach(a => a.on = false); renderList(); });
        document.getElementById('tkaEnabled').addEventListener('change', e => document.getElementById('tkaWho').classList.toggle('tka-off', !e.target.checked));
        document.getElementById('tkaSave').addEventListener('click', async () => {
            const btn = document.getElementById('tkaSave'); btn.disabled = true;
            try {
                const d = await (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({
                    action: 'save', enabled: document.getElementById('tkaEnabled').checked, speech_input: document.getElementById('tkaSpeech').checked,
                    daily_limit: Number(document.getElementById('tkaLimit').value || 100), analysts: analysts.filter(a => a.on).map(a => a.id),
                    mode: (document.querySelector('input[name=tkaMode]:checked') || {}).value || 'chain',
                    live_model: document.getElementById('tkaLiveModel').value, live_voice: document.getElementById('tkaLiveVoice').value,
                    live_minutes: Number(document.getElementById('tkaLiveMinutes').value || 30) }) })).json();
                if (!d.success) { alert(d.error || tt('save_failed')); return; }
                apply(d);
                const s = document.getElementById('tkaSaved'); s.style.display = ''; setTimeout(() => { s.style.display = 'none'; }, 2500);
            } finally { btn.disabled = false; }
        });
        fetch(API).then(r => r.json()).then(apply);
    })();
    </script>
    <script src="../../assets/js/ai-settings.js?v=6"></script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
