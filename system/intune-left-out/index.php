<?php
/**
 * System - Maintenance - Assets whose Intune device is left out (GH #512).
 *
 * The Intune import can bring in only some devices - company-owned ones, say
 * (System -> Integrations -> Microsoft 365 -> Intune -> Import -> Devices to
 * import). A device imported before that the filter now leaves out is not
 * deleted and its asset is not touched; it is listed here for a person to
 * check - retire it, move it, or tick its kind again. Read only: each row opens
 * the asset, whose Intune tab says the same.
 *
 * The list and its count are intuneExcludedAssets() / intuneCountExcludedAssets()
 * (includes/intune_device_filter.php).
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/functions.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

$current_page = 'intune-left-out';
require_once __DIR__ . '/../includes/page_gate.php';
require_once '../../includes/intune_device_filter.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . $path_prefix . 'auth/login.php');
    exit;
}

$LIMIT = 500;
$rows = [];
$total = 0;
$failed = false;
try {
    $conn = connectToDatabase();
    if (!intuneExcludedColumnReady($conn)) throw new RuntimeException('intune_devices.excluded_datetime missing - Database Verification not run');
    $total = intuneCountExcludedAssets($conn);
    $rows = intuneExcludedAssets($conn, $LIMIT);
} catch (Throwable $e) {
    error_log('intune-left-out: ' . $e->getMessage());
    $failed = true;
}
$e = function (string $k, array $p = []): string { return htmlspecialchars(t('system.intune_left_out.' . $k, $p)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.intune_left_out.heading'))); ?></title>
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
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page on .ium-wrap). */
        .ium-wrap { height: calc(100vh - 48px); overflow-y: auto; background: var(--app-bg, #f5f7fa); }
        .ium-back { display: inline-flex; align-items: center; gap: 6px; font-size: var(--font-size-md, 13px); color: var(--sys-accent, #546e7a); text-decoration: none; margin: 0 0 var(--space-3, 12px); }
        .ium-back:hover { text-decoration: underline; }
        table.ium { width: 100%; border-collapse: collapse; background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); overflow: hidden; }
        table.ium th, table.ium td { text-align: left; padding: 10px var(--space-3, 12px); border-bottom: 1px solid var(--border-soft, #f2f2f2); font-size: var(--font-size-md, 13px); color: var(--text, #444); vertical-align: top; }
        table.ium th { background: var(--surface-3, #f9fafb); font-weight: 600; font-size: var(--font-size-sm, 12px); }
        table.ium tr:last-child td { border-bottom: none; }
        table.ium a { color: var(--sys-accent, #546e7a); }
        .ium-dim { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); }
        .ium-empty { background: var(--success-bg, #ecfdf5); border: 1px solid var(--success-border, #b7e1c4); color: var(--success-text, #065f46); border-radius: var(--radius-xl, 10px); padding: var(--space-5, 20px); font-size: var(--font-size-lg, 14px); }
        .ium-error { color: var(--danger-text, #c0392b); font-size: var(--font-size-md, 13px); }
        .ium-note { font-size: var(--font-size-sm, 12px); color: var(--text-faint, #999); margin-top: 10px; }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo $path_prefix; ?>assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-module="system" data-mobile-page="intune-left-out">
    <?php include '../includes/header.php'; ?>

    <div class="ium-wrap sys-page">
        <a class="ium-back" href="../maintenance/">&larr; <?php echo htmlspecialchars(t('system.maintenance.back')); ?></a>
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $e('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $e('intro'); ?></p>
        </div></div>

        <?php if ($failed): ?>
            <p class="ium-error"><?php echo $e('load_failed'); ?></p>
        <?php elseif (!$rows): ?>
            <div class="ium-empty"><?php echo $e('none'); ?></div>
        <?php else: ?>
            <table class="ium">
                <thead><tr>
                    <th><?php echo $e('col_asset'); ?></th>
                    <th><?php echo $e('col_device'); ?></th>
                    <th><?php echo $e('col_owner'); ?></th>
                    <th><?php echo $e('col_since'); ?></th>
                    <th><?php echo $e('col_seen'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $owner = strtolower((string)$r['owner']);
                    $owner = in_array($owner, ['company', 'personal'], true) ? $owner : 'unknown'; ?>
                    <tr>
                        <td><a href="<?php echo $path_prefix; ?>asset-management/?asset_id=<?php echo (int)$r['asset_id']; ?>"><?php echo htmlspecialchars($r['hostname'] ?: ('#' . $r['asset_id'])); ?></a></td>
                        <td><?php echo htmlspecialchars((string)$r['device_name']); ?></td>
                        <td><?php echo $e('owner_' . $owner); ?></td>
                        <td class="ium-dim"><?php echo htmlspecialchars(fmt_local((string)$r['excluded_datetime'])); ?></td>
                        <td class="ium-dim"><?php echo $r['last_sync_datetime'] ? htmlspecialchars(fmt_local((string)$r['last_sync_datetime'])) : '-'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="ium-note"><?php echo $total > count($rows) ? $e('more', ['n' => count($rows), 'total' => $total]) : $e('count', ['n' => $total]); ?></p>
        <?php endif; ?>
    </div>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
