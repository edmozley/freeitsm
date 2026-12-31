<?php
/**
 * System - Trust Center (includes/trust_center.php; Enterprise readiness roadmap item 5,
 * decided with Ed 22 Dec 2026).
 *
 * Facts about this install for the people who have to vouch for it: the AI features and
 * where each one sends, what the AI activity log keeps, confidential tickets and AI, and
 * the security picture. READ ONLY - every line is read from the settings as the page opens
 * and links to the setting behind it. Print turns it into a PDF for an auditor without an
 * account.
 *
 * Who may open it is the page's own setting (administrators only by default); the System
 * gate asks trustCenterAllowed() through $system_page_grant. Only administrators see, and
 * may change, that setting (api/system/trust_center.php).
 *
 * @wiki Trust-Center
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
require_once '../../includes/trust_center.php';
I18n::initFromSession();
Tz::init();

$current_page = 'trust-center';
$system_page_grant = ['trust_center' => true];
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

$h = fn(string $k, array $p = []) => htmlspecialchars(t('system.trust.' . $k, $p));
$facts = null;
$isAdmin = false;
try {
    $conn = connectToDatabase();
    $facts = trustCenterFacts($conn);
    $isAdmin = analystIsAdmin($conn, (int)$_SESSION['analyst_id']);
} catch (Throwable $e) {
    error_log('[system/trust-center] ' . $e->getMessage());
}
$link = fn(?string $url) => $url === null ? '' : htmlspecialchars($path_prefix . $url);
$rowHtml = function (array $r) use ($h, $link): string {
    $badge = '<span class="tc-state tc-' . htmlspecialchars($r['state']) . '">' . $h('state_' . $r['state']) . '</span>';
    $text = htmlspecialchars($r['text']);
    $go = $r['link'] ? ' <a class="tc-link" href="' . $link($r['link']) . '">' . $h('open_setting') . '</a>' : '';
    return '<li>' . $badge . '<span class="tc-text">' . $text . $go . '</span></li>';
};
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.trust.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }
        .tc-container { height: calc(100vh - 48px); overflow-y: auto; }
        .tc-meta { display: flex; flex-wrap: wrap; gap: var(--space-3, 12px); align-items: center; font-size: var(--font-size-md, 13px); color: var(--text-muted); margin-bottom: var(--space-4, 16px); }
        .tc-note { background: var(--info-bg, var(--surface-hover)); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px) var(--space-4, 16px); margin-bottom: var(--space-4, 16px); font-size: var(--font-size-md, 13px); line-height: 1.6; color: var(--text); }
        .tc-panel { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: var(--space-4, 16px); margin-bottom: var(--space-4, 16px); }
        .tc-panel h2 { font-size: var(--font-size-lg, 14px); margin: 0 0 var(--space-3, 12px); color: var(--text); }
        .tc-list { list-style: none; margin: 0; padding: 0; }
        .tc-list li { display: flex; gap: var(--space-3, 12px); align-items: baseline; padding: var(--space-2, 8px) 0; border-bottom: 1px solid var(--border-soft); font-size: var(--font-size-md, 13px); color: var(--text); line-height: 1.5; }
        .tc-list li:last-child { border-bottom: none; }
        .tc-state { flex: 0 0 auto; min-width: 64px; text-align: center; font-size: var(--font-size-sm, 12px); font-weight: 600; border-radius: var(--radius-md, 6px); padding: 0 var(--space-2, 8px); }
        .tc-ok { background: var(--success-bg); color: var(--success-text); }
        .tc-warn { background: var(--warning-bg); color: var(--warning-text); }
        .tc-info { background: var(--surface-hover); color: var(--text); }
        .tc-off { background: var(--surface-hover); color: var(--text-muted); }
        .tc-link { margin-left: var(--space-1, 4px); font-size: var(--font-size-sm, 12px); color: var(--accent); }
        .tc-table-wrap { overflow-x: auto; margin-top: var(--space-3, 12px); }
        .tc-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .tc-table th, .tc-table td { text-align: left; padding: var(--space-2, 8px); border-bottom: 1px solid var(--border-soft); vertical-align: top; color: var(--text); }
        .tc-table th { color: var(--text-muted); font-weight: 600; white-space: nowrap; }
        .tc-muted { color: var(--text-muted); }
        .tc-err { color: var(--danger-text); }
        .tc-field label { font-size: var(--font-size-md, 13px); color: var(--text); }
        .tc-choice { display: flex; gap: var(--space-2, 8px); align-items: baseline; padding: var(--space-1, 4px) 0; }
        .tc-hint { font-size: var(--font-size-sm, 12px); color: var(--text-muted); margin: var(--space-1, 4px) 0 0 var(--space-5, 20px); line-height: 1.5; }
        .tc-people { max-height: 220px; overflow-y: auto; border: 1px solid var(--border-soft); border-radius: var(--radius-md, 6px); padding: var(--space-1, 4px) var(--space-2, 8px); margin: var(--space-2, 8px) 0 0 var(--space-5, 20px); }
        .tc-people label { display: flex; gap: var(--space-2, 8px); align-items: center; padding: var(--space-1, 4px) 0; font-size: var(--font-size-md, 13px); color: var(--text); }
        .btn { display: inline-flex; align-items: center; gap: var(--space-2, 8px); padding: var(--space-2, 8px) var(--space-4, 16px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; text-decoration: none; }
        .btn-primary { background: var(--accent); color: var(--on-accent); }
        .btn-secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); }
        .btn:disabled { opacity: .55; cursor: progress; }
        .tc-actions { display: flex; gap: var(--space-2, 8px); align-items: center; margin-top: var(--space-4, 16px); }
        .tc-saved { color: var(--success-text); font-size: var(--font-size-md, 13px); }
        /* Print = the PDF for an auditor: the facts only, no menus or settings. */
        @media print {
            .header, .sys-header, nav, .tc-no-print, #tcAccess { display: none !important; }
            .tc-container { height: auto; overflow: visible; }
            .tc-panel { break-inside: avoid; border-color: var(--border); }
            .tc-link { display: none; }
        }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=222">
</head>
<body data-mobile-module="system" data-mobile-page="trust-center">
    <?php include '../includes/header.php'; ?>

    <div class="tc-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $h('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $h('intro'); ?></p>
        </div></div>

        <?php if ($facts === null): ?>
            <p class="tc-err"><?php echo $h('could_not_read'); ?></p>
        <?php else: ?>
        <div class="tc-meta">
            <span><?php echo $h('version', ['version' => $facts['version']]); ?></span>
            <span id="tcGenerated" data-utc="<?php echo htmlspecialchars($facts['generated']); ?>"><?php echo $h('generated', ['date' => $facts['generated'] . ' UTC']); ?></span>
            <button type="button" class="btn btn-secondary tc-no-print" id="tcPrint"><?php echo $h('print'); ?></button>
        </div>
        <div class="tc-note"><?php echo $h('facts_not_claims'); ?></div>

        <div class="tc-panel" id="ai">
            <h2><?php echo $h('ai_heading'); ?></h2>
            <ul class="tc-list"><?php foreach ($facts['ai']['rows'] as $r) echo $rowHtml($r); ?></ul>
            <div class="tc-table-wrap">
                <table class="tc-table">
                    <thead><tr><th><?php echo $h('col_feature'); ?></th><th><?php echo $h('col_status'); ?></th><th><?php echo $h('col_provider'); ?></th><th><?php echo $h('col_model'); ?></th><th><?php echo $h('col_host'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($facts['ai']['features'] as $f): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($f['label']); ?></td>
                            <td><span class="tc-state <?php echo $f['on'] ? 'tc-info' : 'tc-off'; ?>"><?php echo $h($f['on'] ? 'feature_on' : 'feature_off'); ?></span></td>
                            <td><?php echo $f['on'] ? htmlspecialchars($f['provider']) : '<span class="tc-muted">-</span>'; ?></td>
                            <td><?php echo $f['on'] ? htmlspecialchars($f['model']) : '<span class="tc-muted">-</span>'; ?></td>
                            <td><?php echo $f['on'] ? htmlspecialchars($f['host']) : '<span class="tc-muted">-</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="tc-panel" id="security">
            <h2><?php echo $h('sec_heading'); ?></h2>
            <ul class="tc-list"><?php foreach ($facts['security']['rows'] as $r) echo $rowHtml($r); ?></ul>
        </div>

        <?php if ($isAdmin): ?>
        <div class="tc-panel" id="tcAccess">
            <h2><?php echo $h('access_heading'); ?></h2>
            <div class="tc-field">
                <label class="tc-choice"><input type="radio" name="tcAccess" value="admins"> <?php echo $h('access_admins'); ?></label>
                <div class="tc-hint"><?php echo $h('access_admins_hint'); ?></div>
                <label class="tc-choice"><input type="radio" name="tcAccess" value="named"> <?php echo $h('access_named'); ?></label>
                <div class="tc-hint"><?php echo $h('access_named_hint'); ?></div>
                <div class="tc-people" id="tcPeople"></div>
                <label class="tc-choice"><input type="radio" name="tcAccess" value="all"> <?php echo $h('access_all'); ?></label>
                <div class="tc-hint"><?php echo $h('access_all_hint'); ?></div>
            </div>
            <div class="tc-actions">
                <button class="btn btn-primary" id="tcSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
                <span class="tc-saved" id="tcSaved" hidden></span>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <script>
    (function () {
        const $ = id => document.getElementById(id);
        const T = (k, p) => (window.t ? window.t('system.trust.' + k, p) : k);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const g = $('tcGenerated');
        if (g) {
            try { if (window.fmtDateTime && window.parseUTCDate) g.textContent = T('generated', { date: window.fmtDateTime(window.parseUTCDate(g.dataset.utc)) }); } catch (e) { /* keep the UTC text */ }
        }
        if ($('tcPrint')) $('tcPrint').addEventListener('click', () => window.print());
        if (!$('tcAccess')) return;

        const API = '../../api/system/trust_center.php';
        const showPeople = () => { $('tcPeople').hidden = (document.querySelector('input[name=tcAccess]:checked') || {}).value !== 'named'; };
        document.querySelectorAll('input[name=tcAccess]').forEach(r => r.addEventListener('change', showPeople));

        (async () => {
            const d = await (await fetch(API + '?action=settings')).json();
            if (!d.success) return;
            const r = document.querySelector('input[name=tcAccess][value="' + d.access + '"]');
            if (r) r.checked = true;
            $('tcPeople').innerHTML = d.analysts.map(a => '<label><input type="checkbox" value="' + a.id + '"' + (a.on ? ' checked' : '') + '> ' + esc(a.name)
                + ' <span class="tc-muted">' + esc(a.username) + (a.admin ? ' - ' + esc(T('is_admin')) : '') + '</span></label>').join('');
            showPeople();
        })();

        $('tcSave').addEventListener('click', async () => {
            const access = (document.querySelector('input[name=tcAccess]:checked') || {}).value || 'admins';
            const people = Array.from(document.querySelectorAll('#tcPeople input:checked')).map(c => Number(c.value));
            $('tcSave').disabled = true;
            try {
                const d = await (await fetch(API + '?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'save', access, people }) })).json();
                if (!d.success) { alert(d.error || T('save_failed')); return; }
                $('tcSaved').textContent = T('saved'); $('tcSaved').hidden = false;
                setTimeout(() => { $('tcSaved').hidden = true; }, 3000);
            } catch (e) { alert(T('save_failed')); } finally { $('tcSave').disabled = false; }
        });
    })();
    </script>
    <script src="../../assets/js/mobile.js?v=106"></script>
</body>
</html>
