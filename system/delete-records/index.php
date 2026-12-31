<?php
/**
 * System - Maintenance - Delete records (GH #530).
 *
 * Pick an asset or a person, see everything that depends on it, then Retire it
 * (where it can be - it keeps its history) or Delete it into the tool's own bin,
 * typing its name to confirm. The Bin tab lists what was deleted and Restores it.
 * Administrators only (the System module). Every rule is in includes/record_delete.php;
 * the page is assets/js/delete-records.js over api/system/delete_records.php.
 *
 * @wiki Delete-Records-Developer-Guide
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/functions.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

$current_page = 'delete-records';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

$e = function (string $k, array $p = []): string { return htmlspecialchars(t('system.delete_records.' . $k, $p)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.delete_records.heading'))); ?></title>
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/inbox.css?v=99">
    <style>
        body {
            /* System's dark accent is a LIGHT colour, so --on-accent is pinned too
               (see system/debug-tools/index.php). */
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page on .dr-wrap). */
        .dr-wrap { height: calc(100vh - 48px); overflow-y: auto; background: var(--app-bg, #f5f7fa); }
        .dr-back { display: inline-flex; align-items: center; gap: 6px; font-size: var(--font-size-md, 13px); color: var(--sys-accent, #546e7a); text-decoration: none; margin: 0 0 var(--space-3, 12px); }
        .dr-back:hover { text-decoration: underline; }
        .dr-tabs { display: flex; gap: var(--space-1, 4px); border-bottom: 1px solid var(--border, #e5e7eb); margin: 0 0 var(--space-4, 16px); }
        .dr-tab { background: none; border: none; border-bottom: 2px solid transparent; padding: var(--space-2, 8px) 14px; font-size: var(--font-size-lg, 14px); color: var(--text-dim, #888); cursor: pointer; margin-bottom: -1px; }
        .dr-tab.active { color: var(--text, #333); border-bottom-color: var(--sys-accent, #546e7a); font-weight: 600; }
        .dr-card { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); padding: var(--space-4, 16px) 18px; margin: 0 0 var(--space-4, 16px); }
        .dr-card h3 { margin: 0 0 var(--space-2, 8px); font-size: var(--font-size-lg, 14px); color: var(--text, #333); }
        .dr-find { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dr-find select, .dr-find input, .dr-confirm input, .dr-keep select { padding: var(--space-2, 8px) 10px; border: 1px solid var(--border, #d6dde3); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); }
        .dr-find input { flex: 1; min-width: 220px; }
        .dr-results { margin: 10px 0 0; display: flex; flex-direction: column; gap: var(--space-1, 4px); }
        .dr-result { text-align: left; background: var(--surface-3, #f6f7f8); border: 1px solid transparent; border-radius: var(--radius-md, 6px); padding: var(--space-2, 8px) 10px; cursor: pointer; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .dr-result:hover, .dr-result.active { border-color: var(--sys-accent, #546e7a); }
        .dr-dim { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); }
        .dr-head { display: flex; align-items: baseline; gap: var(--space-3, 12px); flex-wrap: wrap; margin: 0 0 10px; }
        .dr-head h2 { margin: 0; font-size: var(--font-size-xl, 16px); color: var(--text, #333); }
        .dr-head a { font-size: var(--font-size-md, 13px); color: var(--sys-accent, #546e7a); }
        table.dr { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        table.dr th { text-align: left; padding: 7px 9px; color: var(--text-dim, #888); font-weight: 600; border-bottom: 1px solid var(--border-soft, #eee); }
        table.dr td { padding: 7px 9px; border-bottom: 1px solid var(--border-soft, #f4f4f4); color: var(--text, #444); vertical-align: top; }
        table.dr code { font-size: var(--font-size-sm, 12px); }
        .dr-warn { padding: 10px var(--space-3, 12px); border-radius: var(--radius-md, 6px); background: var(--warning-bg, #fff7e6); color: var(--warning-text, #92400e); margin: 0 0 var(--space-3, 12px); font-size: var(--font-size-md, 13px); }
        .dr-stop { padding: 10px var(--space-3, 12px); border-radius: var(--radius-md, 6px); background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); margin: 0 0 var(--space-3, 12px); font-size: var(--font-size-md, 13px); }
        .dr-confirm { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dr-confirm input { min-width: 260px; }
        .dr-danger { background: var(--surface, #fff); border: 1px solid var(--danger-accent, #d13438); color: var(--danger-accent, #d13438); }
        .dr-danger:hover:not([disabled]) { background: var(--danger-bg, #fee2e2); }
        .btn[disabled] { opacity: .5; cursor: not-allowed; }
        .dr-keep { display: flex; gap: 10px; align-items: center; margin: 0 0 var(--space-3, 12px); font-size: var(--font-size-md, 13px); color: var(--text, #444); }
        .dr-empty { color: var(--text-dim, #888); font-size: var(--font-size-md, 13px); }
        .dr-hint { margin: 0 0 10px; font-size: var(--font-size-md, 13px); color: var(--text-dim, #666); line-height: 1.5; }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo $path_prefix; ?>assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-module="system" data-mobile-page="delete-records">
    <?php include '../includes/header.php'; ?>

    <div class="dr-wrap sys-page">
        <a class="dr-back" href="../maintenance/">&larr; <?php echo htmlspecialchars(t('system.maintenance.back')); ?></a>
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $e('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $e('intro'); ?></p>
        </div></div>

        <div class="dr-tabs" role="tablist">
            <button type="button" class="dr-tab active" data-tab="delete" role="tab"><?php echo $e('tab_delete'); ?></button>
            <button type="button" class="dr-tab" data-tab="bin" role="tab"><?php echo $e('tab_bin'); ?></button>
        </div>

        <div id="drDelete">
            <div class="dr-card">
                <div class="dr-find">
                    <label class="dr-dim" for="drKind"><?php echo $e('kind'); ?></label>
                    <select id="drKind">
                        <option value="asset"><?php echo $e('kind_asset'); ?></option>
                        <option value="person"><?php echo $e('kind_person'); ?></option>
                        <option value="company"><?php echo $e('kind_company'); ?></option>
                    </select>
                    <input type="search" id="drSearch" placeholder="<?php echo $e('search'); ?>" autocomplete="off">
                </div>
                <div class="dr-results" id="drResults"></div>
            </div>
            <div id="drPreview"></div>
        </div>

        <div id="drBin" hidden>
            <div class="dr-card">
                <div class="dr-keep">
                    <label for="drKeep"><?php echo $e('bin_keep'); ?></label>
                    <select id="drKeep"></select>
                </div>
                <div id="drBinList"></div>
            </div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    window.APP_BASE = <?php echo json_encode(defined('BASE_URL') ? BASE_URL : '/'); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script src="../../assets/js/delete-records.js?v=2"></script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
