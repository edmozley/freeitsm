<?php
/**
 * System - Profile photos (discussion #545).
 *
 * Two install-wide ticks, both OFF until an administrator chooses (wiki Profile-Photos-Design):
 *   people_photos_show  - show photos where FreeITSM draws initials today
 *   people_photos_self  - analysts may set their own photo in Preferences
 * Where each directory brings photos from is a tick on that directory (System -> Sign-in
 * and directories); who may change other people's photos is a Tickets permission in
 * System -> Roles. This page says so, and counts what is stored, by where it came from.
 *
 * The ticks are rendered SERVER-SIDE (the date-formats page explains why): a page that
 * fetched them would show a guess when the fetch failed, and Save would write it back.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/person_photos.php';
I18n::initFromSession();

$current_page = 'profile-photos';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

$ready = false; $show = false; $self = false; $counts = []; $importing = 0;
try {
    $conn = connectToDatabase();
    $ready = personPhotosReady($conn);
    $show = personPhotoSetting($conn, 'people_photos_show');
    $self = personPhotoSetting($conn, 'people_photos_self');
    if ($ready) {
        foreach ($conn->query("SELECT owner_type, source, COUNT(*) AS n FROM person_photos GROUP BY owner_type, source")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $counts[$r['owner_type']][$r['source']] = (int)$r['n'];
        }
    }
    try { $importing = (int)$conn->query("SELECT COUNT(*) FROM auth_providers WHERE import_photos = 1")->fetchColumn(); } catch (Throwable $e) { $importing = 0; }
} catch (Throwable $e) {
    error_log('[system/profile-photos] ' . $e->getMessage());
}
$total = fn(string $type) => array_sum($counts[$type] ?? []);
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="<?php echo $e(I18n::getLocale()); ?>" data-theme="<?php echo $e(Theme::active()); ?>" data-theme-mode="<?php echo $e(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $e(pageTitle('system', t('system.photos.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body {
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }
        .pp-container { height: calc(100vh - 48px); overflow-y: auto; }
        .settings-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
            margin-bottom: var(--space-6, 24px);
        }
        .settings-card h3 { font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--text, #333); margin: 0 0 var(--space-1, 4px) 0; }
        .settings-card .card-desc { font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); margin: 0 0 var(--space-4, 16px) 0; line-height: 1.5; }
        .pp-tick { display: flex; gap: var(--space-3, 12px); align-items: flex-start; margin: var(--space-3, 12px) 0; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .pp-tick input { margin-top: var(--space-1, 4px); }
        .pp-tick small { display: block; color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); margin-top: var(--space-1, 4px); }
        .pp-counts { display: grid; grid-template-columns: max-content max-content; gap: var(--space-1, 4px) var(--space-6, 24px); font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .pp-counts span:nth-child(odd) { color: var(--text-dim, #888); }
        .info-note { margin-top: var(--space-4, 16px); padding: var(--space-3, 12px) var(--space-4, 16px); border-radius: var(--radius-md, 6px); background: var(--surface-2, #f7f8fa); font-size: var(--font-size-md, 13px); color: var(--text-dim, #666); line-height: 1.5; }
        .info-note strong { color: var(--text, #333); }
        .pp-warn { border-left: 3px solid var(--warning, #d97706); }
        .pp-actions { display: flex; align-items: center; gap: var(--space-3, 12px); }
        [data-theme-mode="dark"] .info-note { background: var(--surface-2, #232830); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
</head>
<body data-mobile-module="system" data-mobile-page="profile-photos">
    <?php include '../includes/header.php'; ?>
    <div class="pp-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $e(t('system.photos.title')); ?></h1>
            <p class="sys-subtitle"><?php echo $e(t('system.photos.subtitle')); ?></p>
        </div></div>

        <?php if (!$ready): ?>
            <div class="info-note pp-warn"><?php echo $e(t('system.photos.not_ready')); ?></div>
        <?php elseif (!personPhotoGd()): ?>
            <div class="info-note pp-warn"><?php echo $e(t('system.photos.no_gd')); ?></div>
        <?php endif; ?>

        <form id="ppForm">
            <div class="settings-card">
                <h3 id="showing"><?php echo $e(t('system.photos.show_heading')); ?></h3>
                <p class="card-desc"><?php echo $e(t('system.photos.show_desc')); ?></p>
                <label class="pp-tick"><input type="checkbox" id="ppShow" <?php echo $show ? 'checked' : ''; ?>>
                    <span><?php echo $e(t('system.photos.show')); ?><small><?php echo $e(t('system.photos.show_hint')); ?></small></span></label>
                <label class="pp-tick"><input type="checkbox" id="ppSelf" <?php echo $self ? 'checked' : ''; ?>>
                    <span><?php echo $e(t('system.photos.self')); ?><small><?php echo $e(t('system.photos.self_hint')); ?></small></span></label>
            </div>

            <div class="settings-card">
                <h3 id="sources"><?php echo $e(t('system.photos.sources_heading')); ?></h3>
                <p class="card-desc"><?php echo $e(t('system.photos.sources_desc')); ?></p>
                <ul class="card-desc">
                    <li><?php echo $e(t('system.photos.source_hand')); ?></li>
                    <li><?php echo $e(t('system.photos.source_dir')); ?></li>
                    <li><?php echo $e(t('system.photos.source_who')); ?></li>
                </ul>
                <div class="info-note"><strong><?php echo $e(t('system.photos.importing', ['n' => $importing])); ?></strong>
                    <?php echo $e(t('system.photos.importing_hint')); ?></div>
            </div>

            <div class="settings-card">
                <h3 id="stored"><?php echo $e(t('system.photos.stored_heading')); ?></h3>
                <div class="pp-counts">
                    <span><?php echo $e(t('system.photos.stored_people')); ?></span><span><?php echo (int)$total('user'); ?></span>
                    <span><?php echo $e(t('system.photos.stored_analysts')); ?></span><span><?php echo (int)$total('analyst'); ?></span>
                    <?php foreach (['manual', 'self', 'api', 'entra', 'ldap'] as $src): $n = ($counts['user'][$src] ?? 0) + ($counts['analyst'][$src] ?? 0); if (!$n) continue; ?>
                        <span><?php echo $e(t('system.photos.from_' . $src)); ?></span><span><?php echo (int)$n; ?></span>
                    <?php endforeach; ?>
                </div>
                <div class="info-note"><?php echo $e(t('system.photos.privacy_note')); ?></div>
            </div>

            <div class="pp-actions">
                <button type="submit" class="btn btn-primary"><?php echo $e(t('common.save')); ?></button>
            </div>
        </form>
    </div>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>
    document.getElementById('ppForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        const btn = this.querySelector('button[type="submit"]');
        btn.disabled = true;
        try {
            const resp = await fetch('../../api/settings/save_system_settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ settings: {
                    people_photos_show: document.getElementById('ppShow').checked ? '1' : '0',
                    people_photos_self: document.getElementById('ppSelf').checked ? '1' : '0'
                } })
            });
            const data = await resp.json();
            showToast(data.success ? window.t('system.photos.saved') : (data.error || window.t('system.photos.save_failed')), data.success ? 'success' : 'error');
        } catch (err) {
            showToast(window.t('system.photos.save_failed'), 'error');
        }
        btn.disabled = false;
    });
    </script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
