<?php
/**
 * System - Translations (GH #329, from @pappas81's idea in #303).
 *
 * Choose a language and see how complete it is; download the strings it is missing,
 * translate them anywhere, upload them back - every line is checked as the project's own
 * pipeline checks it, and what passes is used straight away. Nothing is written into the
 * application (lang/*.php): uploads live in the database, and pages read a cache file.
 * Administrators only. Rules: includes/lang_overrides.php; page: assets/js/translations.js.
 *
 * @wiki Translations-Upload-Developer-Guide
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/functions.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

$current_page = 'translations';
require_once __DIR__ . '/../includes/page_gate.php';
require_once '../../includes/lang_overrides.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

// The cache the pages read is rebuilt from the table whenever this page opens - so a temp
// folder emptied by a restart (when uploads/ is not writable) is filled again.
try { langOverridesRebuildAll(connectToDatabase()); } catch (Throwable $ex) { error_log('translations rebuild: ' . $ex->getMessage()); }

$locales = langOverridesLocales();
$current = I18n::getLocale();
$pick = isset($locales[$_GET['locale'] ?? '']) ? $_GET['locale'] : (isset($locales[$current]) ? $current : array_key_first($locales));
$e = function (string $k, array $p = []): string { return htmlspecialchars(t('system.translations.' . $k, $p)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.translations.heading'))); ?></title>
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/inbox.css?v=99">
    <style>
        body {
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page on .tr-wrap). */
        .tr-wrap { height: calc(100vh - 48px); overflow-y: auto; background: var(--app-bg, #f5f7fa); }
        .tr-card { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); padding: var(--space-4, 16px) 18px; margin: 0 0 var(--space-4, 16px); }
        .tr-card h3 { margin: 0 0 var(--space-2, 8px); font-size: var(--font-size-lg, 14px); color: var(--text, #333); }
        .tr-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .tr-row select { padding: var(--space-2, 8px) 10px; border: 1px solid var(--border, #d6dde3); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); }
        .tr-summary { font-size: var(--font-size-md, 13px); color: var(--text, #444); margin: 10px 0 0; }
        .tr-bar { height: 8px; border-radius: var(--radius-sm, 4px); background: var(--surface-3, #eef0f2); overflow: hidden; margin: var(--space-2, 8px) 0 0; display: flex; }
        .tr-bar span { display: block; height: 100%; }
        .tr-bar .shipped { background: var(--sys-accent, #546e7a); }
        .tr-bar .uploaded { background: var(--success-accent, #16a34a); }
        .tr-hint { margin: 0 0 10px; font-size: var(--font-size-md, 13px); color: var(--text-dim, #666); line-height: 1.5; }
        table.tr { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        table.tr th { text-align: left; padding: 7px 9px; color: var(--text-dim, #888); font-weight: 600; border-bottom: 1px solid var(--border-soft, #eee); }
        table.tr td { padding: 6px 9px; border-bottom: 1px solid var(--border-soft, #f4f4f4); color: var(--text, #444); }
        table.tr td.num, table.tr th.num { text-align: right; }
        .tr-missing { color: var(--warning-text, #92400e); font-weight: 600; }
        .tr-link { background: none; border: none; color: var(--sys-accent, #546e7a); cursor: pointer; font-size: var(--font-size-md, 13px); padding: 0; text-decoration: underline; }
        .tr-results { margin: 10px 0 0; font-size: var(--font-size-md, 13px); }
        .tr-results li { margin: 3px 0; }
        .tr-results .bad { color: var(--danger-text, #991b1b); }
        .tr-results code { font-size: var(--font-size-sm, 12px); }
        .tr-dim { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo $path_prefix; ?>assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-module="system" data-mobile-page="translations">
    <?php include '../includes/header.php'; ?>

    <div class="tr-wrap sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $e('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $e('intro'); ?></p>
        </div></div>

        <div class="tr-card">
            <div class="tr-row">
                <label for="trLocale"><?php echo $e('language'); ?></label>
                <select id="trLocale">
                    <?php foreach ($locales as $code => $name): ?>
                    <option value="<?php echo htmlspecialchars($code); ?>"<?php echo $code === $pick ? ' selected' : ''; ?>><?php echo htmlspecialchars($name . ' (' . $code . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <p class="tr-summary" id="trSummary"></p>
            <div class="tr-bar" id="trBar"></div>
        </div>

        <div class="tr-card">
            <h3><?php echo $e('steps_heading'); ?></h3>
            <p class="tr-hint"><?php echo $e('steps_hint'); ?></p>
            <div class="tr-row">
                <button type="button" class="btn btn-primary" id="trDownload"><?php echo $e('download'); ?></button>
                <input type="file" id="trFiles" accept=".tsv,.zip" multiple hidden>
                <button type="button" class="btn btn-primary" id="trUpload"><?php echo $e('upload'); ?></button>
                <button type="button" class="btn btn-secondary" id="trExport"><?php echo $e('export'); ?></button>
                <button type="button" class="btn btn-secondary" id="trRemoveAll"><?php echo $e('remove'); ?></button>
            </div>
            <ul class="tr-results" id="trResults"></ul>
        </div>

        <div class="tr-card">
            <h3><?php echo $e('parts_heading'); ?></h3>
            <div id="trTable"></div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script src="../../assets/js/translations.js?v=1"></script>
    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
