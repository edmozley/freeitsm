<?php
/**
 * System - Security overview: every way someone outside can reach this FreeITSM, on one page.
 *
 * READ ONLY - nothing here changes a setting. Each "way in" says whether it is on, the facts
 * (how many keys, links, channels), what protects it, anything worth a second look (amber),
 * and links to where it is set up and where its activity is logged. Then the addresses that
 * are banned right now, by either ban.
 *
 * The rows are securityOverview() (includes/security_overview.php); this page only draws them.
 * tests/security-overview-coverage.php keeps the list honest: every endpoint reachable without
 * a normal session (tests/module-access-coverage.php) must belong to a row here.
 *
 * @wiki Security-Overview
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/functions.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

$current_page = 'security-overview';
require_once __DIR__ . '/../includes/page_gate.php';
require_once '../../includes/security_overview.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

$data = null;
try {
    $data = securityOverview(connectToDatabase());
} catch (Throwable $ex) {
    error_log('security overview: ' . $ex->getMessage());
}
$e = function (string $k, array $p = []): string { return htmlspecialchars(t('system.secover.' . $k, $p)); };
$link = function (?string $url) use ($path_prefix): string { return $url === null ? '' : htmlspecialchars($path_prefix . $url); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.secover.heading'))); ?></title>
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/inbox.css?v=99">
    <style>
        body {
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page on .so-wrap). */
        .so-wrap { height: calc(100vh - 48px); overflow-y: auto; background: var(--app-bg, #f5f7fa); }
        .so-summary { display: flex; flex-wrap: wrap; gap: 10px; margin: 0 0 18px; }
        .so-stat { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); padding: 10px 14px; min-width: 150px; }
        .so-stat b { display: block; font-size: var(--font-size-2xl, 20px); color: var(--text, #333); }
        .so-stat span { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); }
        .so-stat.warn { border-color: var(--warning-border, #f5d48a); background: var(--warning-bg, #fff8e1); }
        .so-stat.warn b, .so-stat.warn span { color: var(--warning-text, #92400e); }
        .so-group { margin: 22px 0 var(--space-2, 8px); font-size: var(--font-size-lg, 14px); font-weight: 600; color: var(--text, #333); }
        .so-door { display: grid; grid-template-columns: minmax(180px, 1fr) minmax(0, 2.4fr) auto; gap: 6px 18px; align-items: start;
                   background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); padding: var(--space-3, 12px) 14px; margin-bottom: var(--space-2, 8px); }
        .so-name { font-weight: 600; color: var(--text, #333); font-size: var(--font-size-md, 13px); }
        .so-what { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); margin-top: 3px; }
        .so-pill { display: inline-block; margin-top: 6px; padding: 1px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 600; }
        .so-pill.on { background: var(--success-bg, #e6f4ea); color: var(--success-text, #065f46); }
        .so-pill.off { background: var(--surface-3, #f3f4f6); color: var(--text-muted, #666); }
        .so-pill.always { background: var(--info-bg, #e8f0fe); color: var(--info-text, #1e3a8a); }
        .so-body { font-size: var(--font-size-md, 13px); color: var(--text, #444); }
        .so-body ul { margin: 0; padding-left: 18px; }
        .so-body li { margin: 2px 0; }
        .so-label { font-size: var(--font-size-xs, 11px); font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--text-dim, #888); margin: 6px 0 2px; }
        .so-label:first-child { margin-top: 0; }
        .so-warn { margin-top: var(--space-2, 8px); padding: 6px 10px; border-left: 3px solid var(--warning-accent, #f59e0b); background: var(--warning-bg, #fff8e1); color: var(--warning-text, #92400e); border-radius: var(--radius-sm, 4px); }
        .so-items { margin: var(--space-1, 4px) 0 0; padding-left: 18px; }
        .so-items li { margin: 1px 0; }
        .so-items a { color: var(--warning-text, #92400e); font-weight: 600; }
        .so-more { list-style: none; margin-left: -18px; font-style: italic; }
        .so-links { display: flex; flex-direction: column; gap: 6px; white-space: nowrap; }
        .so-links a { font-size: var(--font-size-md, 13px); color: var(--accent); text-decoration: none; }
        .so-links a:hover { text-decoration: underline; }
        table.so-bans { width: 100%; border-collapse: collapse; background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); overflow: hidden; }
        table.so-bans th, table.so-bans td { text-align: left; padding: var(--space-2, 8px) var(--space-3, 12px); border-bottom: 1px solid var(--border-soft, #f2f2f2); font-size: var(--font-size-md, 13px); color: var(--text, #444); }
        table.so-bans th { background: var(--surface-3, #f9fafb); font-size: var(--font-size-sm, 12px); }
        .so-none { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        .so-foot { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); margin: 18px 0 var(--space-2, 8px); }
        .so-error { color: var(--danger-text, #c0392b); font-size: var(--font-size-md, 13px); }
        /* Phone: one column per way in - name, then the facts, then the links. Phone only. */
        @media (max-width: 768px) {
            .so-door { grid-template-columns: 1fr; }
            .so-links { flex-direction: row; flex-wrap: wrap; gap: 14px; }
            /* TRAP: mobile.css makes every System table a nowrap sideways scroller; this one is short. */
            table.so-bans { white-space: normal !important; }
        }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo $path_prefix; ?>assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-module="system" data-mobile-page="security-overview">
    <?php include '../includes/header.php'; ?>

    <div class="so-wrap sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $e('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $e('intro'); ?></p>
        </div></div>

        <?php if ($data === null): ?>
            <p class="so-error"><?php echo $e('load_failed'); ?></p>
        <?php else:
            $on = 0; $warn = 0;
            foreach ($data['doors'] as $d) { if ($d['state'] !== 'off') $on++; if ($d['warn']) $warn++; }
        ?>
            <div class="so-summary">
                <div class="so-stat"><b><?php echo $on; ?></b><span><?php echo $e('stat_on', ['n' => count($data['doors'])]); ?></span></div>
                <div class="so-stat<?php echo $warn ? ' warn' : ''; ?>"><b><?php echo $warn; ?></b><span><?php echo $e('stat_warn'); ?></span></div>
                <div class="so-stat<?php echo $data['bans'] ? ' warn' : ''; ?>"><b><?php echo count($data['bans']); ?></b><span><?php echo $e('stat_bans'); ?></span></div>
            </div>

            <?php foreach (SECURITY_OVERVIEW_GROUPS as $g):
                $doors = array_values(array_filter($data['doors'], fn($d) => $d['group'] === $g));
                if (!$doors) continue; ?>
                <h2 class="so-group"><?php echo $e('group_' . $g); ?></h2>
                <?php foreach ($doors as $d): ?>
                <div class="so-door" id="door-<?php echo htmlspecialchars($d['key']); ?>">
                    <div>
                        <div class="so-name"><?php echo $e('door.' . $d['key']); ?></div>
                        <div class="so-what"><?php echo $e('door.' . $d['key'] . '_what'); ?></div>
                        <span class="so-pill <?php echo $d['state'] === 'off' ? 'off' : ($d['state'] === 'always' ? 'always' : 'on'); ?>"><?php echo $e('state_' . $d['state']); ?></span>
                    </div>
                    <div class="so-body">
                        <?php if ($d['facts']): ?>
                            <div class="so-label"><?php echo $e('label_facts'); ?></div>
                            <ul><?php foreach ($d['facts'] as $f): ?><li><?php echo htmlspecialchars($f); ?></li><?php endforeach; ?></ul>
                        <?php endif; ?>
                        <?php if ($d['guards']): ?>
                            <div class="so-label"><?php echo $e('label_guards'); ?></div>
                            <ul><?php foreach ($d['guards'] as $f): ?><li><?php echo htmlspecialchars($f); ?></li><?php endforeach; ?></ul>
                        <?php endif; ?>
                        <?php foreach ($d['warn'] as $w): ?>
                            <?php if (is_array($w)): /* names WHICH, each linking to where it is fixed */ ?>
                            <div class="so-warn"><?php echo htmlspecialchars($w['text']); ?>
                                <ul class="so-items"><?php foreach ($w['items'] as $it): ?><li><a href="<?php echo $link($it['url']); ?>"><?php echo htmlspecialchars($it['name']); ?></a></li><?php endforeach; ?>
                                <?php if ($w['more'] > 0): ?><li class="so-more"><?php echo $e('and_more', ['n' => $w['more']]); ?></li><?php endif; ?></ul>
                            </div>
                            <?php else: ?><div class="so-warn"><?php echo htmlspecialchars($w); ?></div><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <div class="so-links">
                        <?php if ($d['settings'] !== null): ?><a href="<?php echo $link($d['settings']); ?>"><?php echo $e('link_settings'); ?></a><?php endif; ?>
                        <?php if ($d['log'] !== null): ?><a href="<?php echo $link($d['log']); ?>"><?php echo $e('link_log'); ?></a><?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <h2 class="so-group" id="bans"><?php echo $e('bans_heading'); ?></h2>
            <?php if (!$data['bans']): ?>
                <p class="so-none"><?php echo $e('bans_none'); ?></p>
            <?php else: ?>
                <table class="so-bans">
                    <thead><tr><th><?php echo $e('bans_address'); ?></th><th><?php echo $e('bans_by'); ?></th><th><?php echo $e('bans_until'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($data['bans'] as $b): ?>
                        <tr><td><?php echo htmlspecialchars($b['ip']); ?></td><td><?php echo $e('ban_' . $b['by']); ?></td>
                            <td class="so-when" data-utc="<?php echo htmlspecialchars((string)$b['until']); ?>"><?php echo htmlspecialchars((string)$b['until']); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <p class="so-foot"><?php echo $e('foot'); ?></p>
        <?php endif; ?>
    </div>
    <script>
    // Ban end times in the reader's zone and format (tz.js).
    document.querySelectorAll('.so-when[data-utc]').forEach(td => { if (td.dataset.utc && window.fmtDateTime) td.textContent = fmtDateTime(td.dataset.utc); });
    </script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
