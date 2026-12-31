<?php
/**
 * Files → Settings.
 *
 * Five tabs, five capabilities (files/settings/manifest.php). Only the tabs this
 * analyst may use are rendered at all; api/files/settings.php checks the same
 * capability again for every read and write.
 *
 *   Folders  every folder that exists - including ones the viewer cannot open -
 *            with Take ownership, the way back into an orphaned folder.
 *   Storage  where the bytes live on the server, and the largest upload.
 *   Versions what is offered when a file of the same name is uploaded, and how
 *            many versions of each file are kept.
 *   Sharing  how a file in Files is attached to a record: a link, a copy, or either.
 *   Recycle bin  how long deleted files and folders are kept before they are
 *            deleted for good (the files_recycle_purge job).
 *
 * Behaviour is in assets/js/files-settings.js.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

require_once '../../includes/settings_manifest.php';
requireModuleAccess('files');

$settingsManifest = settingsManifestFor('files');
$visibleTabs      = settingsVisibleTabs(connectToDatabase(), (int) $_SESSION['analyst_id'], $settingsManifest);
$activeTabId      = settingsFirstTabId($visibleTabs);
if (!empty($_GET['tab']) && settingsTabVisible($visibleTabs, (string) $_GET['tab'])) {
    $activeTabId = (string) $_GET['tab'];
}

$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'files'];
$tt = fn(string $k) => htmlspecialchars(t('files.settings.' . $k));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('files', t('files.nav.settings'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        /* Full-width settings page. ⚠️ max-width alone is not enough: inbox.css's
           `.container { margin: 30px auto }` would keep the gutters. */
        .container { height: calc(100vh - 62px); overflow-y: auto; max-width: none; width: 100%; margin: 0; padding: var(--space-4, 16px) 30px 30px; box-sizing: border-box; }
        .tab:hover { color: var(--fil-accent); }
        .tab.active { color: var(--fil-accent); border-bottom-color: var(--fil-accent); }
        .set-row { display: grid; grid-template-columns: 300px 1fr; gap: var(--space-5, 20px); padding: var(--space-4, 16px) 0; border-bottom: 1px solid var(--border-soft); }
        .set-row:last-of-type { border-bottom: none; }
        .set-row .lbl { font-weight: 600; font-size: var(--font-size-lg, 14px); color: var(--text); }
        .set-row .desc { font-size: var(--font-size-md, 13px); color: var(--text-dim); margin-top: var(--space-1, 4px); line-height: 1.5; }
        .container [hidden] { display: none !important; }   /* .fil-btn's inline-flex would otherwise beat [hidden] */
        .sto-type label { display: inline-flex; align-items: center; gap: 6px; margin-right: 18px; font-size: var(--font-size-lg, 14px); cursor: pointer; }
        .set-row input[type="text"], .set-row input[type="number"], .set-row input[type="password"] {
            padding: var(--space-2, 8px) 10px; border: 1px solid var(--border); border-radius: var(--radius-md, 6px); font-size: var(--font-size-lg, 14px); width: 100%; max-width: 520px;
            background: var(--surface); color: var(--text); box-sizing: border-box; font-family: inherit;
        }
        .set-row .dflt { font-size: var(--font-size-sm, 12px); color: var(--text-dim); margin-top: 5px; }
        .set-actions { display: flex; gap: 10px; align-items: center; margin-top: 18px; }
        .set-box { background: var(--surface-2); border: 1px solid var(--border-soft); border-radius: var(--radius-lg, 8px); padding: 14px var(--space-4, 16px); font-size: var(--font-size-md, 13px); margin: 6px 0 var(--space-4, 16px); line-height: 1.55; }
        .set-box.warn { background: var(--warning-bg); border-color: var(--warning-border); color: var(--warning-text); }
        .set-box code { word-break: break-all; }
        /* GH #424: the Thumbnails tab's progress - a count, a bar, and a tile popping in per thumbnail. */
        .th-counts { font-size: var(--font-size-md, 13px); color: var(--text); line-height: 1.7; }
        .th-counts b { font-variant-numeric: tabular-nums; }
        .th-run { margin-top: var(--space-4, 16px); padding: var(--space-4, 16px); border: 1px solid var(--border-soft); border-radius: var(--radius-xl, 10px); background: var(--surface-2); }
        .th-big { font-size: calc(var(--font-size-4xl, 24px) * 1.4); font-weight: 700; color: var(--text); font-variant-numeric: tabular-nums; line-height: 1; }
        .th-big small { font-size: var(--font-size-lg, 14px); font-weight: 500; color: var(--text-dim); margin-left: var(--space-2, 8px); }
        .th-bar { height: 10px; margin: var(--space-3, 12px) 0; border-radius: 99px; background: var(--border-soft); overflow: hidden; }
        .th-fill { height: 100%; width: 0; border-radius: 99px; background: linear-gradient(90deg, var(--fil-accent, #2563eb), var(--success-text, #16a34a)); transition: width .35s ease; }
        .th-tiles { display: flex; flex-wrap: wrap; gap: var(--space-1, 4px); max-height: 132px; overflow: hidden; }
        .th-tile { width: 18px; height: 14px; border-radius: 3px; background: var(--success-text, #16a34a); opacity: .85; animation: th-pop .32s cubic-bezier(.3, 1.6, .5, 1) both; }
        .th-tile.th-pdf { background: var(--fil-accent, #2563eb); }
        .th-tile.th-skip { background: var(--text-dim, #9ca3af); opacity: .5; }
        @keyframes th-pop { from { transform: scale(0) rotate(-20deg); opacity: 0; } to { transform: none; } }
        @media (prefers-reduced-motion: reduce) { .th-tile { animation: none; } .th-fill { transition: none; } }
        .fil-btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: var(--radius-md, 6px); border: 1px solid var(--border); background: var(--surface); color: var(--text); cursor: pointer; font: inherit; font-size: var(--font-size-md, 13px); }
        .fil-btn.primary { background: var(--fil-accent); border-color: var(--fil-accent); color: var(--fil-on-accent); }
        .fil-btn:disabled { opacity: .5; cursor: default; }
        .fil-folders { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .fil-folders th { text-align: left; font-weight: 600; color: var(--text-muted); padding: var(--space-2, 8px) 10px; border-bottom: 1px solid var(--border); }
        .fil-folders td { padding: var(--space-2, 8px) 10px; border-bottom: 1px solid var(--border-soft); }
        .fil-folders tr.orphan td:first-child { color: var(--danger-text); }
        .fil-pill { display: inline-block; padding: 1px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-sm, 12px); background: var(--surface-2); color: var(--text-muted); }
        .fil-pill.full { background: var(--fil-accent-soft); color: var(--fil-accent); }
        .fil-filter { padding: 7px 10px; border: 1px solid var(--border); border-radius: var(--radius-md, 6px); width: 320px; max-width: 100%; background: var(--surface); color: var(--text); font: inherit; margin-bottom: 10px; }
        @media (max-width: 900px) { .set-row { grid-template-columns: 1fr; gap: var(--space-2, 8px); } }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="files" data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>
    <div class="container">
        <?php if (!$visibleTabs): ?>
            <div class="set-box"><strong><?php echo $tt('no_tabs_title'); ?></strong><br><?php echo $tt('no_tabs_body'); ?></div>
        <?php else: renderSettingsTabBar($visibleTabs, $activeTabId); endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'folders')): ?>
        <div class="tab-content<?php echo $activeTabId === 'folders' ? ' active' : ''; ?>" id="folders-tab" data-capability="<?php echo capKey(Cap::FILES_FOLDERS); ?>">
            <h2 style="margin:0 0 var(--space-1, 4px);font-size:var(--font-size-2xl, 18px)"><?php echo $tt('folders_title'); ?></h2>
            <div class="set-box"><?php echo $tt('folders_intro'); ?></div>
            <input type="search" class="fil-filter" id="folFilter" placeholder="<?php echo $tt('folders_filter'); ?>">
            <table class="fil-folders">
                <thead><tr><th><?php echo $tt('col_folder'); ?></th><th><?php echo $tt('col_entries'); ?></th><th><?php echo $tt('col_files'); ?></th><th><?php echo $tt('col_inherits'); ?></th><th><?php echo $tt('col_your_access'); ?></th><th></th></tr></thead>
                <tbody id="folBody"></tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'storage')): ?>
        <div class="tab-content<?php echo $activeTabId === 'storage' ? ' active' : ''; ?>" id="storage-tab" data-capability="<?php echo capKey(Cap::FILES_STORAGE); ?>">
            <h2 style="margin:0 0 var(--space-1, 4px);font-size:var(--font-size-2xl, 18px)"><?php echo $tt('storage_title'); ?></h2>
            <div class="set-box" id="stoState"></div>
            <div id="stoOffline" hidden>
                <div class="set-row"><div><div class="lbl"><?php echo $tt('offline_limit'); ?></div><div class="desc"><?php echo $tt('offline_limit_desc'); ?></div></div>
                    <div><select id="stoOfflineLimit"></select> <button type="button" class="fil-btn" id="stoOfflineLimitSave"><?php echo htmlspecialchars(t('files.btn.save')); ?></button></div></div>
                <div id="stoOfflineOld"></div>
                <div class="set-actions"><button type="button" class="fil-btn" id="stoOfflineClear"><?php echo $tt('offline_clear'); ?></button><span id="stoOfflineMsg" style="font-size:var(--font-size-md, 13px)"></span></div>
            </div>
            <div class="set-box" id="stoMove" hidden>
                <div id="stoMoveText"></div>
                <div class="set-actions" style="margin-top:10px">
                    <button type="button" class="fil-btn" id="stoRetry" hidden><?php echo $tt('retry_failed'); ?></button>
                    <button type="button" class="fil-btn" id="stoSkip" hidden><?php echo $tt('skip_missing'); ?></button>
                    <button type="button" class="fil-btn" id="stoRemoveOld" hidden><?php echo $tt('remove_old'); ?></button>
                    <button type="button" class="fil-btn" id="stoFinishKeep" hidden><?php echo $tt('finish_keep'); ?></button>
                    <span id="stoMoveMsg" style="font-size:var(--font-size-md, 13px)"></span>
                </div>
            </div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('storage_type'); ?></div><div class="desc"><?php echo $tt('storage_type_desc'); ?></div></div>
                <div class="sto-type">
                    <label><input type="radio" name="stoType" value="local"> <?php echo $tt('type_local'); ?></label>
                    <label><input type="radio" name="stoType" value="s3"> <?php echo $tt('type_s3'); ?></label>
                    <div class="dflt" id="stoLocked" hidden><?php echo $tt('move_locked'); ?></div>
                </div></div>
            <div class="set-row"><div><div class="lbl" id="stoRootLbl"><?php echo $tt('storage_root'); ?></div><div class="desc" id="stoRootDesc"><?php echo $tt('storage_root_desc'); ?></div></div>
                <div><input type="text" id="stoRoot" spellcheck="false"><div class="dflt" id="stoRootDefault"></div></div></div>
            <div id="stoS3" hidden>
                <div class="set-row"><div><div class="lbl"><?php echo $tt('s3_endpoint'); ?></div><div class="desc"><?php echo $tt('s3_endpoint_desc'); ?></div></div>
                    <div><input type="text" id="s3Endpoint" spellcheck="false" placeholder="https://s3.us-east-1.amazonaws.com"><div class="dflt" id="s3Insecure" hidden><strong><?php echo $tt('storage_insecure'); ?></strong></div></div></div>
                <div class="set-row"><div><div class="lbl"><?php echo $tt('s3_region'); ?></div></div>
                    <div><input type="text" id="s3Region" spellcheck="false" placeholder="us-east-1"></div></div>
                <div class="set-row"><div><div class="lbl"><?php echo $tt('s3_bucket'); ?></div><div class="desc"><?php echo $tt('s3_bucket_desc'); ?></div></div>
                    <div><input type="text" id="s3Bucket" spellcheck="false"></div></div>
                <div class="set-row"><div><div class="lbl"><?php echo $tt('s3_key'); ?></div></div>
                    <div><input type="text" id="s3Key" spellcheck="false" autocomplete="off"></div></div>
                <div class="set-row"><div><div class="lbl"><?php echo $tt('s3_secret'); ?></div><div class="desc"><?php echo $tt('s3_secret_desc'); ?></div></div>
                    <div><input type="password" id="s3Secret" spellcheck="false" autocomplete="new-password"></div></div>
                <div class="set-row"><div><div class="lbl"><?php echo $tt('s3_prefix'); ?></div><div class="desc"><?php echo $tt('s3_prefix_desc'); ?></div></div>
                    <div><input type="text" id="s3Prefix" spellcheck="false" placeholder="freeitsm/">
                        <div style="margin-top:10px"><label><input type="checkbox" id="s3PathStyle"> <?php echo $tt('s3_path_style'); ?></label></div>
                        <div class="set-actions" style="margin-top:var(--space-3, 12px)"><button type="button" class="fil-btn" id="s3Test"><?php echo $tt('test'); ?></button><span id="s3TestMsg" style="font-size:var(--font-size-md, 13px)"></span></div>
                    </div></div>
            </div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('max_upload'); ?></div><div class="desc"><?php echo $tt('max_upload_desc'); ?></div></div>
                <div><input type="number" id="stoMax" min="1" style="width:160px"> MB<div class="dflt"><?php echo $tt('max_upload_default'); ?></div></div></div>
            <div class="set-box warn"><?php echo $tt('storage_move_note'); ?></div>
            <div class="set-actions"><button type="button" class="fil-btn primary" id="stoSave"><?php echo htmlspecialchars(t('files.btn.save')); ?></button><span id="stoMsg" style="font-size:var(--font-size-md, 13px)"></span></div>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'sharing')): /* GH #303 */ ?>
        <div class="tab-content<?php echo $activeTabId === 'sharing' ? ' active' : ''; ?>" id="sharing-tab" data-capability="<?php echo capKey(Cap::FILES_SHARING); ?>">
            <h2 style="margin:0 0 var(--space-1, 4px);font-size:var(--font-size-2xl, 18px)"><?php echo $tt('sharing_title'); ?></h2>
            <div class="set-box"><?php echo $tt('sharing_intro'); ?></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('attach_mode'); ?></div><div class="desc"><?php echo $tt('attach_mode_desc'); ?></div></div>
                <div id="shrModes">
                    <?php foreach (['link', 'copy', 'both'] as $m): ?>
                    <label style="display:block;margin:6px 0"><input type="radio" name="shrMode" value="<?php echo $m; ?>"> <strong><?php echo $tt('attach_' . $m); ?></strong> - <span class="desc"><?php echo $tt('attach_' . $m . '_desc'); ?></span></label>
                    <?php endforeach; ?>
                    <div class="dflt"><?php echo $tt('attach_default'); ?></div>
                </div></div>
            <h3 style="margin:18px 0 var(--space-1, 4px);font-size:var(--font-size-xl, 16px)"><?php echo $tt('save_title'); ?></h3>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('save_folder'); ?></div><div class="desc"><?php echo $tt('save_folder_desc'); ?></div></div>
                <div><select id="shrSaveFolder"></select></div></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('save_ticket_folder'); ?></div><div class="desc"><?php echo $tt('save_ticket_folder_desc'); ?></div></div>
                <div><label><input type="checkbox" id="shrTicketFolder"> <?php echo $tt('save_ticket_folder_on'); ?></label></div></div>
            <div class="set-actions"><button type="button" class="fil-btn primary" id="shrSave"><?php echo htmlspecialchars(t('files.btn.save')); ?></button><span id="shrMsg" style="font-size:var(--font-size-md, 13px)"></span></div>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'versions')): /* GH #303 */ ?>
        <div class="tab-content<?php echo $activeTabId === 'versions' ? ' active' : ''; ?>" id="versions-tab" data-capability="<?php echo capKey(Cap::FILES_VERSIONS); ?>">
            <h2 style="margin:0 0 var(--space-1, 4px);font-size:var(--font-size-2xl, 18px)"><?php echo $tt('versions_title'); ?></h2>
            <div class="set-box"><?php echo $tt('versions_intro'); ?></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('conflict_choices'); ?></div><div class="desc"><?php echo $tt('conflict_choices_desc'); ?></div></div>
                <div id="verChoices">
                    <?php foreach (['version', 'rename', 'overwrite', 'skip'] as $c): ?>
                    <label style="display:block;margin:var(--space-1, 4px) 0"><input type="checkbox" value="<?php echo $c; ?>"> <strong><?php echo $tt('choice_' . $c); ?></strong> - <span class="desc"><?php echo $tt('choice_' . $c . '_desc'); ?></span></label>
                    <?php endforeach; ?>
                    <div class="dflt"><?php echo $tt('conflict_choices_default'); ?></div>
                </div></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('conflict_default'); ?></div><div class="desc"><?php echo $tt('conflict_default_desc'); ?></div></div>
                <div><select id="verDefault"></select></div></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('keep_versions'); ?></div><div class="desc"><?php echo $tt('keep_versions_desc'); ?></div></div>
                <div><select id="verKeep"></select><div class="dflt"><?php echo $tt('keep_versions_default'); ?></div></div></div>
            <div class="set-actions"><button type="button" class="fil-btn primary" id="verSave"><?php echo htmlspecialchars(t('files.btn.save')); ?></button><span id="verMsg" style="font-size:var(--font-size-md, 13px)"></span></div>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'recycle')): ?>
        <div class="tab-content<?php echo $activeTabId === 'recycle' ? ' active' : ''; ?>" id="recycle-tab" data-capability="<?php echo capKey(Cap::FILES_RECYCLE); ?>">
            <h2 style="margin:0 0 var(--space-1, 4px);font-size:var(--font-size-2xl, 18px)"><?php echo $tt('recycle_title'); ?></h2>
            <div class="set-box" id="rbState"></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('recycle_days'); ?></div><div class="desc"><?php echo $tt('recycle_days_desc'); ?></div></div>
                <div><input type="number" id="rbDays" min="0" style="width:160px"> <?php echo $tt('recycle_days_unit'); ?><div class="dflt" id="rbNotSet" hidden><?php echo $tt('recycle_not_set'); ?></div></div></div>
            <div class="set-actions"><button type="button" class="fil-btn primary" id="rbSave"><?php echo htmlspecialchars(t('files.btn.save')); ?></button><span id="rbMsg" style="font-size:var(--font-size-md, 13px)"></span></div>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'thumbnails')): ?>
        <div class="tab-content<?php echo $activeTabId === 'thumbnails' ? ' active' : ''; ?>" id="thumbnails-tab" data-capability="<?php echo capKey(Cap::FILES_THUMBNAILS); ?>">
            <h2 style="margin:0 0 var(--space-1, 4px);font-size:var(--font-size-2xl, 18px)"><?php echo $tt('thumbs_title'); ?></h2>
            <p class="desc" style="margin:0 0 10px;color:var(--text-dim);font-size:var(--font-size-md, 13px)"><?php echo $tt('thumbs_intro'); ?></p>
            <div class="set-box" id="thState"></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('thumbs_enabled'); ?></div><div class="desc"><?php echo $tt('thumbs_enabled_desc'); ?></div></div>
                <div><label style="display:inline-flex;gap:var(--space-2, 8px);align-items:center"><input type="checkbox" id="thEnabled"> <?php echo $tt('thumbs_enabled_label'); ?></label></div></div>
            <div class="set-row"><div><div class="lbl"><?php echo $tt('thumbs_backlog'); ?></div><div class="desc"><?php echo $tt('thumbs_backlog_desc'); ?></div></div>
                <div>
                    <div class="th-counts" id="thCounts"></div>
                    <div class="set-actions" style="margin-top:10px">
                        <button type="button" class="fil-btn primary" id="thClear"><?php echo htmlspecialchars(t('files.settings.thumbs_clear')); ?></button>
                        <button type="button" class="fil-btn" id="thPause" hidden><?php echo htmlspecialchars(t('files.settings.thumbs_pause')); ?></button>
                        <button type="button" class="fil-btn" id="thRetry" hidden><?php echo htmlspecialchars(t('files.settings.thumbs_retry')); ?></button>
                        <span id="thMsg" style="font-size:var(--font-size-md, 13px)"></span>
                    </div>
                    <div class="th-run" id="thRun" hidden>
                        <div class="th-big"><span id="thDone">0</span><small id="thOf"></small></div>
                        <div class="th-bar"><div class="th-fill" id="thFill"></div></div>
                        <div class="th-tiles" id="thTiles" aria-hidden="true"></div>
                    </div>
                </div></div>
        </div>
        <?php endif; ?>
    </div>
    <script>window.FILES_API = <?php echo json_encode(BASE_URL . 'api/files/'); ?>;</script>
    <!-- GH #424: the Thumbnails tab draws PDFs with the same module as the desktop. -->
    <script>window.FILES_BOOT = window.FILES_BOOT || { base: <?php echo json_encode(BASE_URL); ?>, api: <?php echo json_encode(BASE_URL . 'api/files/'); ?> };</script>
    <script src="../../assets/js/files-thumbs.js?v=3"></script>
    <script src="../../assets/js/files-settings.js?v=18"></script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
