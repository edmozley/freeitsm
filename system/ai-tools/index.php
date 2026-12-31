<?php
/**
 * System - AI tools (MCP expansion Wave 1, decided with Ed 6 December 2026; wiki
 * MCP-Expansion-Design "System -> AI -> Tools").
 *
 * Which tools Talk and Warbot may use. Both send each answer to the AI provider an
 * administrator set up, so this is about what leaves the install - not what a person may
 * see (every tool still answers only with what the asker could open on screen).
 *
 * THE LIST IS THE REGISTRY: rows come from aiDoorToolRows() (mcpTools() and warbotTools()),
 * so a tool added in a release appears here by itself, ticked unless it is sensitive.
 * MCP is not here - an MCP key's client brings its own AI; its ticks live on the key.
 *
 * State is rendered server-side into the checkboxes, as on System -> AI thinking: a page
 * that fetched its state and failed would show defaults, and Save would write that guess.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
require_once '../../includes/ai_tool_doors.php';
I18n::initFromSession();
Tz::init();

$current_page = 'ai-tools';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];
requireModuleAccess('system');

$h = fn(string $k, array $p = []) => htmlspecialchars(t('system.ai_tools.' . $k, $p));
$rows = [];
$loadError = false;
try {
    $rows = aiDoorToolRows(connectToDatabase());
} catch (Throwable $e) {
    error_log('[system/ai-tools] ' . $e->getMessage());
    $loadError = true;
}
$aiToolModuleNames = getModuleRegistry();
$byModule = [];
foreach ($rows as $r) $byModule[$r['module']][] = $r;
uksort($byModule, fn($a, $b) => strcasecmp($aiToolModuleNames[$a] ?? $a, $aiToolModuleNames[$b] ?? $b));
/** The first sentence of what the AI is told - enough to know what the tool answers. */
$firstSentence = function (string $d): string {
    $d = str_replace(["\u{2014}", "\u{2013}"], '-', trim(preg_replace('/\s+/', ' ', $d)));   // house style: plain hyphens
    return preg_match('/^(.+?[.!?])(\s|$)/u', $d, $m) ? $m[1] : $d;
};
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.ai_tools.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }
        .atl-container { height: calc(100vh - 48px); overflow-y: auto; }
        .atl-leaves { background: var(--warning-bg); border: 1px solid var(--warning-border); color: var(--warning-text); border-radius: var(--radius-lg, 8px); padding: 14px 18px; margin-bottom: 18px; font-size: var(--font-size-md, 13px); line-height: 1.6; }
        .atl-leaves strong { display: block; font-size: var(--font-size-lg, 14px); margin-bottom: var(--space-1, 4px); }
        .atl-leaves ul { margin: 6px 0 0; padding-left: var(--space-5, 20px); }
        .btn { display: inline-flex; align-items: center; gap: var(--space-2, 8px); padding: 10px var(--space-5, 20px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; }
        .btn-primary { background: var(--accent); color: var(--on-accent); }
        .btn-secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); }
        .btn:disabled { opacity: .55; cursor: progress; }
        .atl-panel { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: 6px 0 2px; margin-bottom: 18px; overflow-x: auto; }
        .atl-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .atl-table th, .atl-table td { text-align: left; padding: var(--space-2, 8px) 14px; border-bottom: 1px solid var(--border-soft); vertical-align: top; }
        .atl-table thead th { color: var(--text-muted); font-weight: 600; }
        .atl-table .atl-door { width: 130px; text-align: center; white-space: nowrap; }
        .atl-mod th { background: var(--surface-hover); color: var(--text); font-size: var(--font-size-sm, 12px); text-transform: uppercase; letter-spacing: .5px; }
        .atl-name { font-family: var(--font-mono, monospace); color: var(--text); white-space: nowrap; }
        .atl-what { color: var(--text-muted); line-height: 1.5; }
        .atl-badge { display: inline-block; margin-left: 6px; padding: 1px 7px; border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); background: var(--warning-bg); color: var(--warning-text); border: 1px solid var(--warning-border); font-family: inherit; }
        .atl-na { color: var(--text-faint); font-size: var(--font-size-sm, 12px); }
        .atl-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin: 0 0 26px; }
        .atl-saved { font-size: var(--font-size-md, 13px); color: var(--success-text); }
        .atl-error { color: var(--danger-text); font-size: var(--font-size-md, 13px); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
</head>
<body data-mobile-module="system" data-mobile-page="ai-tools">
    <?php include '../includes/header.php'; ?>

    <div class="atl-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $h('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $h('intro'); ?></p>
        </div></div>

        <div class="atl-leaves">
            <strong><?php echo $h('leaves_title'); ?></strong>
            <?php echo $h('leaves_body'); ?>
            <ul>
                <li><?php echo $h('leaves_sensitive'); ?></li>
                <li><?php echo $h('leaves_new'); ?></li>
                <li><?php echo $h('leaves_warbot'); ?></li>
                <li><?php echo $h('leaves_mcp'); ?></li>
            </ul>
        </div>

        <?php if ($loadError): ?>
            <p class="atl-error" id="atlLoadError"><?php echo $h('load_failed'); ?></p>
        <?php else: ?>
        <div class="atl-panel" id="tools">
            <table class="atl-table">
                <thead><tr>
                    <th><?php echo $h('col_tool'); ?></th>
                    <th><?php echo $h('col_what'); ?></th>
                    <th class="atl-door"><?php echo $h('col_talk'); ?></th>
                    <th class="atl-door"><?php echo $h('col_warbot'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($byModule as $mod => $list): ?>
                    <tr class="atl-mod"><th colspan="4"><?php echo htmlspecialchars($aiToolModuleNames[$mod] ?? ($mod !== '' ? $mod : t('system.ai_tools.module_other'))); ?></th></tr>
                    <?php foreach ($list as $r): ?>
                    <tr>
                        <td><span class="atl-name"><?php echo htmlspecialchars($r['name']); ?></span><?php if ($r['sensitive']): ?><span class="atl-badge" title="<?php echo $h('sensitive_hint'); ?>"><?php echo $h('sensitive'); ?></span><?php endif; ?></td>
                        <td class="atl-what"><?php echo htmlspecialchars($firstSentence($r['description'])); ?></td>
                        <?php foreach (AI_DOORS as $door): $c = $r[$door]; ?>
                        <td class="atl-door">
                            <?php if ($c['available']): ?>
                                <input type="checkbox" data-door="<?php echo $door; ?>" data-tool="<?php echo htmlspecialchars($r['name']); ?>" data-default="<?php echo $c['default'] ? '1' : '0'; ?>"<?php echo $c['on'] ? ' checked' : ''; ?> aria-label="<?php echo htmlspecialchars($r['name'] . ' - ' . t('system.ai_tools.col_' . $door)); ?>">
                            <?php else: ?>
                                <span class="atl-na"><?php echo $h($door === 'warbot' ? 'na_warbot' : 'na_talk'); ?></span>
                            <?php endif; ?>
                        </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="atl-actions">
            <button class="btn btn-primary" id="atlSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            <button class="btn btn-secondary" id="atlDefaults" title="<?php echo $h('defaults_hint'); ?>"><?php echo $h('defaults'); ?></button>
            <span class="atl-saved" id="atlSaved" style="display:none;"></span>
        </div>
        <?php endif; ?>
    </div>
    <script>
    (function () {
        const save = document.getElementById('atlSave');
        if (!save) return;
        const boxes = () => Array.from(document.querySelectorAll('input[data-door]'));
        document.getElementById('atlDefaults').addEventListener('click', () => boxes().forEach(b => { b.checked = b.dataset.default === '1'; }));
        save.addEventListener('click', async () => {
            const body = { action: 'save', talk: {}, warbot: {} };
            boxes().forEach(b => { body[b.dataset.door][b.dataset.tool] = b.checked; });
            save.disabled = true;
            const msg = document.getElementById('atlSaved');
            try {
                const d = await (await fetch('../../api/system/ai_tools.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();
                if (!d.success) { alert(d.error || t('system.ai_tools.save_failed')); return; }
                msg.textContent = t('system.ai_tools.saved', { n: d.changed });
                msg.style.display = '';
                setTimeout(() => { msg.style.display = 'none'; }, 3000);
            } catch (e) {
                alert(t('system.ai_tools.save_failed'));
            } finally { save.disabled = false; }
        });
    })();
    </script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
