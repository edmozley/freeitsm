<?php
/**
 * Asset Management - Servers (vCenter Environment)
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('assets');

$current_page = 'servers';
$path_prefix = '../../';
// #607: the Create assets dialog asks for a company only when there is a choice to make.
$serversTenancy = ['multi' => false, 'active' => 0, 'all' => false, 'default' => 0];
try {
    require_once '../../includes/tenancy.php';
    $tconn = connectToDatabase();
    $serversTenancy = [
        'multi'   => isMultiTenant($tconn),
        'active'  => getActiveTenantId($tconn, (int)($_SESSION['analyst_id'] ?? 0)),
        'all'     => isActiveTenantAll($tconn),
        'default' => getDefaultTenantId($tconn),
    ];
} catch (Exception $e) { /* single company: no picker */ }
$translationNamespaces = ['common', 'asset-management'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('assets', t('asset-management.nav.servers'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        /* Override .main-container's display: flex so .servers-content
           behaves as a normal block (fills the full width) rather than a
           flex item shrinking to its content. */
        .servers-container {
            display: block;
            overflow-y: auto;
            background-color: var(--app-bg, #f5f7fa);
        }

        .servers-content {
            padding: 25px;
        }

        /* Summary Cards — sized so all 8 fit on one row at standard
           laptop widths (1366px+). Slightly tighter padding / icon / gap
           than before; the visible content (large number + small label)
           hasn't changed. */
        .summary-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(145px, 1fr));
            gap: var(--space-3, 12px);
            margin-bottom: 25px;
        }

        .summary-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: 14px var(--space-4, 16px);
            box-shadow: var(--shadow, 0 1px 4px rgba(0, 0, 0, 0.08));
            display: flex;
            align-items: center;
            gap: var(--space-3, 12px);
        }

        .summary-icon {
            width: 38px;
            height: 38px;
            border-radius: var(--radius-lg, 8px);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .summary-icon svg {
            color: var(--on-accent, #fff);
        }

        .summary-icon.vms { background: linear-gradient(135deg, #0078d4, #106ebe); }
        .summary-icon.active { background: linear-gradient(135deg, #107c10, #0b5c0b); }
        .summary-icon.offline { background: linear-gradient(135deg, #d13438, #a4262c); }
        .summary-icon.cpu { background: linear-gradient(135deg, #8764b8, #6b4fa0); }
        .summary-icon.memory { background: linear-gradient(135deg, #e3008c, #b4009e); }
        .summary-icon.disk { background: linear-gradient(135deg, #ff8c00, #d67200); }
        .summary-icon.hosts { background: linear-gradient(135deg, #00b7c3, #008b94); }
        .summary-icon.clusters { background: linear-gradient(135deg, #498205, #3b6c04); }

        .summary-info {
            display: flex;
            flex-direction: column;
        }

        .summary-value {
            font-size: var(--font-size-4xl, 24px);
            font-weight: 700;
            color: var(--text, #333);
            line-height: 1.2;
        }

        .summary-label {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            margin-top: 2px;
        }

        /* Toolbar */
        .servers-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            gap: 15px;
        }

        .search-box {
            flex: 1;
            max-width: 400px;
            padding: 10px 14px;
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            background: var(--surface, #fff);
        }

        .search-box:focus {
            outline: none;
            border-color: #107c10;
            box-shadow: 0 0 0 2px rgba(16, 124, 16, 0.1);
        }

        .toolbar-right {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .sync-info {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
        }

        .btn {
            padding: 9px 18px;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: background-color 0.15s;
        }

        .btn-sync {
            background-color: #107c10;
            color: white;
        }

        .btn-sync:hover {
            background-color: #0b5c0b;
        }

        .btn-sync:disabled {
            background-color: var(--text-faint, #999);
            cursor: not-allowed;
        }

        .btn-sync svg {
            transition: transform 0.3s;
        }

        .btn-sync.syncing svg {
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            100% { transform: rotate(360deg); }
        }

        /* Server Table */
        .servers-table-wrapper {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            box-shadow: var(--shadow, 0 1px 4px rgba(0, 0, 0, 0.08));
            overflow: hidden;
        }

        .servers-table {
            width: 100%;
            border-collapse: collapse;
        }

        .servers-table thead th {
            padding: var(--space-3, 12px) var(--space-4, 16px);
            text-align: left;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            color: var(--text-muted, #666);
            text-transform: uppercase;
            letter-spacing: 0.3px;
            background-color: var(--surface-3, #f8f9fa);
            border-bottom: 2px solid var(--border, #e0e0e0);
            cursor: pointer;
            user-select: none;
            white-space: nowrap;
        }

        .servers-table thead th:hover {
            background-color: var(--surface-hover, #eef0f2);
        }

        .servers-table thead th .sort-arrow {
            display: inline-block;
            margin-left: var(--space-1, 4px);
            font-size: var(--font-size-xs, 11px);
            color: var(--text-faint, #bbb);
        }

        .servers-table thead th.sorted .sort-arrow {
            color: var(--text, #333);
        }

        .servers-table tbody td {
            padding: 10px var(--space-4, 16px);
            font-size: var(--font-size-md, 13px);
            color: var(--text, #333);
            border-bottom: 1px solid var(--surface-hover, #f0f0f0);
        }

        .servers-table tbody tr:hover {
            background-color: var(--surface-3, #f9f9f9);
        }

        .server-name {
            font-weight: 600;
            font-family: monospace;
            font-size: var(--font-size-md, 13px);
        }

        /* GH #199: Hyper-V reports and the hosts-and-clusters view. */
        .hv-panel { margin: 0 0 14px; padding: var(--space-3, 12px) 14px; border: 1px solid var(--border, #e0e0e0); border-radius: var(--radius-lg, 8px); background: var(--surface, #fff); font-size: var(--font-size-md, 13px); }
        .hv-panel-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
        .hv-conn { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; padding: var(--space-1, 4px) 0; }
        .hv-pill { display: inline-block; padding: 1px 9px; border-radius: 99px; font-size: var(--font-size-sm, 12px); font-weight: 600; }
        .hv-ok { background: var(--success-bg, #dcfce7); color: var(--success-text, #15803d); }
        .hv-warn { background: var(--warning-bg, #fef3c7); color: var(--warning-text, #a16207); }
        .hv-bad { background: var(--danger-bg, #fee2e2); color: var(--danger-text, #b91c1c); }
        .hv-muted { background: var(--surface-hover, #f3f4f6); color: var(--text-muted, #666); }
        .hv-sub { color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }
        .hv-table { width: 100%; border-collapse: collapse; margin-top: var(--space-2, 8px); }
        .hv-table th, .hv-table td { text-align: left; padding: 5px var(--space-2, 8px); border-top: 1px solid var(--border, #eee); font-size: var(--font-size-md, 13px); }
        .hv-flag { margin-left: 6px; font-size: var(--font-size-xs, 11px); }
        .storage-heading { margin: 14px 0 6px; font-size: var(--font-size-md, 13px); }
        /* #296 review: a collector that has gone quiet, or storage that keeps failing - the words, not only a pill. */
        .hv-silent { flex-basis: 100%; margin-top: var(--space-1, 4px); font-size: var(--font-size-md, 13px); font-weight: 600; color: var(--danger-text, #b42318); }
        .storage-cluster { margin-top: 10px; color: var(--text, #333); }
        .storage-read { margin-top: var(--space-1, 4px); overflow-wrap: anywhere; }
        .storage-scroll { max-width: 100%; overflow-x: auto; }
        .storage-scroll:focus-visible { outline: 2px solid var(--accent, #0078d4); outline-offset: 2px; }
        .storage-table { min-width: 850px; }
        .storage-table .storage-capacity { text-align: right; white-space: nowrap; }
        .storage-table .storage-name { min-width: 150px; max-width: 300px; overflow-wrap: anywhere; }
        .storage-table td { vertical-align: top; }
        /* The estate tree (Hosts / Clusters tiles). Rows wrap rather than scroll on a phone. */
        .summary-card.clickable { cursor: pointer; transition: box-shadow 0.15s, transform 0.15s; }
        .summary-card.clickable:hover, .summary-card.clickable:focus-visible { box-shadow: 0 2px 10px rgba(0, 0, 0, 0.15); transform: translateY(-1px); outline: none; }
        .summary-card.clickable.open { box-shadow: 0 0 0 2px var(--accent, #0078d4); }
        .estate-group { padding: 10px 0 var(--space-1, 4px); border-top: 1px solid var(--border, #eee); }
        .estate-group:first-child { border-top: none; }
        .estate-group-head { display: flex; gap: var(--space-2, 8px); align-items: center; flex-wrap: wrap; margin-bottom: 6px; }
        .estate-cluster { margin: var(--space-1, 4px) 0 6px 6px; padding-left: 10px; border-left: 2px solid var(--border, #e0e0e0); }
        .estate-cluster-head { display: flex; gap: var(--space-2, 8px); align-items: center; flex-wrap: wrap; padding: 3px 0; }
        .estate-hosts { display: flex; flex-wrap: wrap; gap: 6px; padding: var(--space-1, 4px) 0 2px var(--space-1, 4px); }
        .estate-host { display: inline-flex; flex-direction: column; gap: 2px; min-width: 140px; padding: 6px 10px; border: 1px solid var(--border, #e0e0e0); border-radius: var(--radius-md, 6px); background: var(--surface, #fff); color: var(--text, #333); font: inherit; text-align: left; cursor: pointer; }
        .estate-host:hover, .estate-host.active { border-color: var(--accent, #0078d4); }
        .estate-host.gone { opacity: 0.6; }
        .estate-host strong { font-size: var(--font-size-md, 13px); }
        .estate-host .hv-pill { align-self: flex-start; }
        .estate-src { display: inline-block; padding: 1px var(--space-2, 8px); border-radius: 99px; font-size: var(--font-size-xs, 11px); font-weight: 600; background: var(--accent-soft, #e8f1fb); color: var(--accent, #0078d4); }
        .filter-chip.host-chip { display: inline-flex; gap: 6px; align-items: center; }
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
        }

        .status-badge.active {
            background-color: #e8f5e9;
            color: #2e7d32;
        }

        .status-badge.offline {
            background-color: #ffebee;
            color: #c62828;
        }

        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
        }

        .status-dot.active {
            background-color: #4caf50;
        }

        .status-dot.offline {
            background-color: #ef5350;
        }

        .mono {
            font-family: monospace;
            font-size: var(--font-size-md, 13px);
        }

        .text-muted {
            color: var(--text-faint, #aaa);
        }

        .empty-state {
            text-align: center;
            padding: 60px var(--space-5, 20px);
            color: var(--text-dim, #888);
        }

        .empty-state svg {
            color: var(--border, #ccc);
            margin-bottom: 15px;
        }

        .empty-state h3 {
            margin: 0 0 var(--space-2, 8px) 0;
            font-size: var(--font-size-xl, 16px);
            color: var(--text-muted, #666);
        }

        .empty-state p {
            margin: 0;
            font-size: var(--font-size-lg, 14px);
        }

        .server-count {
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
        }

        /* Sync message */
        .sync-message {
            padding: 10px var(--space-4, 16px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            margin-bottom: 15px;
            display: none;
        }

        .sync-message.success {
            display: block;
            background-color: var(--success-bg, #e8f5e9);
            color: var(--success-text, #2e7d32);
            border: 1px solid var(--success-accent, #c8e6c9);
        }

        .sync-message.error {
            display: block;
            background-color: var(--danger-bg, #ffebee);
            color: var(--danger-text, #c62828);
            border: 1px solid var(--danger-accent, #ffcdd2);
        }

        /* Filter chips */
        .filter-chips {
            display: flex;
            gap: var(--space-2, 8px);
            margin-left: 15px;
        }

        .filter-chip {
            padding: 6px 14px;
            border-radius: 20px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
            cursor: pointer;
            border: 1px solid var(--border, #ddd);
            background: var(--surface, #fff);
            color: var(--text-muted, #666);
            transition: all 0.15s;
        }

        .filter-chip:hover {
            border-color: #107c10;
            color: #107c10;
        }

        .filter-chip.active {
            background-color: #107c10;
            color: white;
            border-color: #107c10;
        }

        /* Clickable rows */
        .servers-table tbody tr {
            cursor: pointer;
        }

        /* Detail Modal */
        .detail-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            justify-content: center;
            align-items: flex-start;
            padding: 40px var(--space-5, 20px);
            overflow-y: auto;
        }

        .detail-overlay.open {
            display: flex;
        }

        .detail-modal {
            background: var(--surface, #fff);
            border-radius: var(--radius-xl, 10px);
            width: 100%;
            max-width: 900px;
            max-height: calc(100vh - 80px);
            display: flex;
            flex-direction: column;
            box-shadow: var(--shadow, 0 8px 30px rgba(0,0,0,0.2));
        }

        .detail-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 18px var(--space-6, 24px);
            border-bottom: 1px solid var(--border, #e0e0e0);
            flex-shrink: 0;
        }

        .detail-header h2 {
            margin: 0;
            font-size: var(--font-size-2xl, 18px);
            font-family: monospace;
            color: var(--text, #333);
        }

        .detail-header .status-badge {
            margin-left: var(--space-3, 12px);
        }

        .detail-close {
            background: none;
            border: none;
            font-size: var(--font-size-4xl, 24px);
            cursor: pointer;
            color: var(--text-dim, #888);
            padding: var(--space-1, 4px) var(--space-2, 8px);
            border-radius: var(--radius-sm, 4px);
        }

        .detail-close:hover {
            background: var(--surface-hover, #f0f0f0);
            color: var(--text, #333);
        }

        .detail-body {
            padding: var(--space-6, 24px);
            overflow-y: auto;
            flex: 1;
        }

        .detail-section {
            margin-bottom: var(--space-5, 20px);
        }

        .detail-section h3 {
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text-muted, #666);
            text-transform: uppercase;
            letter-spacing: 0.3px;
            margin: 0 0 10px 0;
            padding-bottom: 6px;
            border-bottom: 1px solid var(--border-soft, #eee);
        }

        .detail-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: var(--space-2, 8px) var(--space-6, 24px);
        }

        .detail-item {
            display: flex;
            justify-content: space-between;
            padding: 5px 0;
        }

        .detail-item .label {
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #888);
        }

        .detail-item .value {
            font-size: var(--font-size-md, 13px);
            color: var(--text, #333);
            font-weight: 500;
            text-align: right;
        }

        .raw-section {
            margin-top: 10px;
        }

        .raw-toggle {
            background: var(--surface-3, #f5f7fa);
            border: 1px solid var(--border, #ddd);
            border-radius: 5px;
            padding: var(--space-2, 8px) 14px;
            font-size: var(--font-size-sm, 12px);
            cursor: pointer;
            color: var(--text-muted, #666);
        }

        .raw-toggle:hover {
            background: var(--surface-hover, #eef0f2);
            color: var(--text, #333);
        }

        .raw-json {
            display: none;
            margin-top: 10px;
            background: #1e1e1e;
            color: #d4d4d4;
            border-radius: var(--radius-md, 6px);
            padding: var(--space-4, 16px);
            font-family: monospace;
            font-size: var(--font-size-sm, 12px);
            line-height: 1.5;
            overflow-x: auto;
            max-height: 400px;
            overflow-y: auto;
            white-space: pre-wrap;
            word-break: break-all;
        }

        .raw-json.open {
            display: block;
        }

        .raw-json .json-key { color: #9cdcfe; }
        .raw-json .json-string { color: #ce9178; }
        .raw-json .json-number { color: #b5cea8; }
        .raw-json .json-bool { color: #569cd6; }
        .raw-json .json-null { color: #569cd6; }

        .detail-disks-table, .detail-nics-table {
            width: 100%;
            border-collapse: collapse;
            font-size: var(--font-size-md, 13px);
        }

        .detail-disks-table th, .detail-nics-table th {
            text-align: left;
            font-size: var(--font-size-xs, 11px);
            color: var(--text-dim, #888);
            font-weight: 600;
            padding: 6px 10px;
            border-bottom: 1px solid var(--border-soft, #eee);
        }

        .detail-disks-table td, .detail-nics-table td {
            padding: 6px 10px;
            color: var(--text, #333);
            border-bottom: 1px solid var(--app-bg, #f5f5f5);
        }
        /* #607: tick boxes, the selection bar and the Asset column. */
        .servers-table .col-tick { width: 36px; text-align: center; cursor: default; }
        .servers-table .col-tick input { width: 16px; height: 16px; cursor: pointer; }
        .vm-select-bar[hidden] { display: none; }   /* TRAP: display:flex below would beat [hidden] */
        .vm-select-bar { display: flex; align-items: center; gap: var(--space-2, 8px); font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        .vm-asset-link { color: var(--accent, #2563eb); text-decoration: none; }
        .vm-asset-link:hover { text-decoration: underline; }
        .vm-asset-tag { font-size: var(--font-size-xs, 11px); color: var(--text-muted, #666); margin-left: var(--space-1, 4px); }
    </style>
    <?php /* Mobile-friendly opt-in (#937). AFTER this page's own <style> so its
             @media rules win on ties. Every rule inside is gated at 768px. */ ?>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body>
    <?php include '../includes/header.php'; ?>

    <div class="main-container servers-container">
        <div class="servers-content">
            <!-- Summary Cards -->
            <div class="summary-cards" id="summaryCards">
                <div class="summary-card">
                    <div class="summary-icon vms">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect>
                            <rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect>
                            <line x1="6" y1="6" x2="6.01" y2="6"></line>
                            <line x1="6" y1="18" x2="6.01" y2="18"></line>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="totalVMs">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.total_vms')); ?></span>
                    </div>
                </div>
                <div class="summary-card">
                    <div class="summary-icon active">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                            <polyline points="22 4 12 14.01 9 11.01"></polyline>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="activeVMs">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.active')); ?></span>
                    </div>
                </div>
                <div class="summary-card">
                    <div class="summary-icon offline">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="15" y1="9" x2="9" y2="15"></line>
                            <line x1="9" y1="9" x2="15" y2="15"></line>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="offlineVMs">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.offline')); ?></span>
                    </div>
                </div>
                <div class="summary-card">
                    <div class="summary-icon cpu">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="4" y="4" width="16" height="16" rx="2" ry="2"></rect>
                            <rect x="9" y="9" width="6" height="6"></rect>
                            <line x1="9" y1="1" x2="9" y2="4"></line>
                            <line x1="15" y1="1" x2="15" y2="4"></line>
                            <line x1="9" y1="20" x2="9" y2="23"></line>
                            <line x1="15" y1="20" x2="15" y2="23"></line>
                            <line x1="20" y1="9" x2="23" y2="9"></line>
                            <line x1="20" y1="14" x2="23" y2="14"></line>
                            <line x1="1" y1="9" x2="4" y2="9"></line>
                            <line x1="1" y1="14" x2="4" y2="14"></line>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="totalCPU">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.total_vcpus')); ?></span>
                    </div>
                </div>
                <div class="summary-card">
                    <div class="summary-icon memory">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M6 19v-3"></path>
                            <path d="M10 19v-3"></path>
                            <path d="M14 19v-3"></path>
                            <path d="M18 19v-3"></path>
                            <path d="M8 11V9"></path>
                            <path d="M16 11V9"></path>
                            <path d="M12 11V9"></path>
                            <rect x="2" y="11" width="20" height="5" rx="1"></rect>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="totalMemory">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.total_memory')); ?></span>
                    </div>
                </div>
                <div class="summary-card">
                    <div class="summary-icon disk">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <ellipse cx="12" cy="5" rx="9" ry="3"></ellipse>
                            <path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"></path>
                            <path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"></path>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="totalDisk">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.total_storage')); ?></span>
                    </div>
                </div>
                <div class="summary-card clickable" role="button" tabindex="0" onclick="toggleEstate()" onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); toggleEstate(); }">
                    <div class="summary-icon hosts">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect>
                            <line x1="6" y1="6" x2="6.01" y2="6"></line>
                            <line x1="10" y1="6" x2="10.01" y2="6"></line>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="hostCount">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.hosts')); ?></span>
                    </div>
                </div>
                <div class="summary-card clickable" role="button" tabindex="0" onclick="toggleEstate()" onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); toggleEstate(); }">
                    <div class="summary-icon clusters">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="3"></circle>
                            <circle cx="19" cy="5" r="2"></circle>
                            <circle cx="5" cy="5" r="2"></circle>
                            <circle cx="19" cy="19" r="2"></circle>
                            <circle cx="5" cy="19" r="2"></circle>
                            <line x1="12" y1="9" x2="12" y2="3"></line>
                            <line x1="14.5" y1="13.5" x2="17.5" y2="17.5"></line>
                            <line x1="9.5" y1="13.5" x2="6.5" y2="17.5"></line>
                        </svg>
                    </div>
                    <div class="summary-info">
                        <span class="summary-value" id="clusterCount">-</span>
                        <span class="summary-label"><?php echo htmlspecialchars(t('asset-management.servers.clusters')); ?></span>
                    </div>
                </div>
            </div>

            <?php /* Every source's hosts and clusters, opened from the Hosts and Clusters tiles. */ ?>
            <div class="hv-panel estate-panel" id="estatePanel" style="display:none;">
                <div class="hv-panel-head"><strong><?php echo htmlspecialchars(t('asset-management.servers.estate_title')); ?></strong>
                    <span class="hv-sub"><?php echo htmlspecialchars(t('asset-management.servers.estate_hint')); ?></span></div>
                <div id="estateBody"></div>
            </div>

            <!-- Sync Message -->
            <div class="sync-message" id="syncMessage"></div>

            <?php /* GH #199: Hyper-V is pushed by a collector, so there is no Sync for it - this
                     says when each connection last reported, and lists its hosts and clusters. */ ?>
            <div class="hv-panel" id="hvPanel" style="display:none;">
                <div class="hv-panel-head"><strong><?php echo htmlspecialchars(t('asset-management.hyperv.servers_title')); ?></strong>
                    <a href="#" id="hvHostsToggle" onclick="event.preventDefault(); toggleEstate(true)"><?php echo htmlspecialchars(t('asset-management.hyperv.servers_hosts')); ?></a></div>
                <div id="hvConnections"></div>
                <div id="hvStorage"></div>
            </div>

            <?php /* #607: live assets whose VM has gone - offered for retirement, never retired for you. */ ?>
            <div id="vmGoneNotice" hidden></div>

            <!-- Toolbar -->
            <div class="servers-toolbar">
                <input type="text" class="search-box" id="searchBox" placeholder="<?php echo htmlspecialchars(t('asset-management.servers.search_placeholder')); ?>">
                <div class="filter-chips">
                    <span class="filter-chip active" data-filter="all" onclick="setFilter('all')"><?php echo htmlspecialchars(t('asset-management.servers.filter_all')); ?></span>
                    <span class="filter-chip" data-filter="active" onclick="setFilter('active')"><?php echo htmlspecialchars(t('asset-management.servers.active')); ?></span>
                    <span class="filter-chip" data-filter="offline" onclick="setFilter('offline')"><?php echo htmlspecialchars(t('asset-management.servers.offline')); ?></span>
                    <span class="filter-chip active host-chip" id="hostChip" style="display:none;" onclick="setHostFilter(null)"></span>
                </div>
                <div class="toolbar-right">
                    <?php /* #607: shown while VMs are ticked. */ ?>
                    <span class="vm-select-bar" id="vmSelectBar" hidden>
                        <span id="vmSelectCount"></span>
                        <button type="button" class="btn btn-secondary" onclick="clearVmSelection()"><?php echo htmlspecialchars(t('asset-management.vm_assets.clear')); ?></button>
                        <button type="button" class="btn btn-primary" id="vmCreateBtn" onclick="openVmCreate()"><?php echo htmlspecialchars(t('asset-management.vm_assets.create_btn')); ?></button>
                    </span>
                    <span class="sync-info" id="syncInfo"></span>
                    <button class="btn btn-sync" id="syncBtn" onclick="syncVCenter()">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="23 4 23 10 17 10"></polyline>
                            <polyline points="1 20 1 14 7 14"></polyline>
                            <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
                        </svg>
                        <?php echo htmlspecialchars(t('asset-management.servers.sync_hypervisors')); ?>
                    </button>
                </div>
            </div>

            <!-- Server Table -->
            <div class="servers-table-wrapper">
                <table class="servers-table" id="serversTable">
                    <thead>
                        <tr>
                            <th class="col-tick" scope="col"><input type="checkbox" id="vmTickAll" onclick="tickAllVms(this.checked)" aria-label="<?php echo htmlspecialchars(t('asset-management.vm_assets.select_all')); ?>"></th>
                            <th onclick="sortTable('name')"><?php echo htmlspecialchars(t('asset-management.servers.col_name')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('source_name')"><?php echo htmlspecialchars(t('asset-management.servers.col_source')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('power_state')"><?php echo htmlspecialchars(t('asset-management.servers.col_status')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('num_cpu')"><?php echo htmlspecialchars(t('asset-management.servers.col_vcpu')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('memory_gb')"><?php echo htmlspecialchars(t('asset-management.servers.col_memory')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('hard_disk_size_gb')"><?php echo htmlspecialchars(t('asset-management.servers.col_storage')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('ip_address')"><?php echo htmlspecialchars(t('asset-management.servers.col_ip')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('host')"><?php echo htmlspecialchars(t('asset-management.servers.col_host')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('cluster')"><?php echo htmlspecialchars(t('asset-management.servers.col_cluster')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('guest_os')"><?php echo htmlspecialchars(t('asset-management.servers.col_guest_os')); ?> <span class="sort-arrow">&#9650;</span></th>
                            <th onclick="sortTable('asset_name')"><?php echo htmlspecialchars(t('asset-management.vm_assets.col_asset')); ?> <span class="sort-arrow">&#9650;</span></th>
                        </tr>
                    </thead>
                    <tbody id="serversBody">
                        <tr><td colspan="12" style="text-align: center; padding: 40px; color: #888;"><?php echo htmlspecialchars(t('asset-management.common.loading')); ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Detail Modal -->
    <div class="detail-overlay" id="detailOverlay" onclick="if(event.target===this)closeDetail()">
        <div class="detail-modal">
            <div class="detail-header">
                <div style="display:flex;align-items:center" id="detailTitle"></div>
                <button class="detail-close" onclick="closeDetail()">&times;</button>
            </div>
            <div class="detail-body" id="detailBody"></div>
        </div>
    </div>

    <script>
        const API_BASE = '../../api/assets/';
        let allServers = [];
        let filteredServers = [];
        let currentSort = { column: 'name', direction: 'asc' };
        let currentFilter = 'all';
        let estateData = [];
        let hostFilter = null;   // {group, name, vdc} - one host's (or Cloud Director VDC's) VMs
        let searchTimeout = null;

        document.addEventListener('DOMContentLoaded', function() {
            VmAssets.init({ base: '../../' });
            // #607: the asset page's "Open in Servers" link searches for its VM.
            const q = new URLSearchParams(window.location.search).get('q');
            if (q) document.getElementById('searchBox').value = q;
            loadServers();

            document.getElementById('searchBox').addEventListener('input', function() {
                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(applyFilters, 300);
            });
        });

        async function loadServers() {
            try {
                const response = await fetch(API_BASE + 'get_servers.php');
                const data = await response.json();

                if (data.success) {
                    allServers = data.servers;
                    vmAssetsReady = !!data.vm_assets_ready;
                    // #607: sortable by asset name; ticks for VMs no longer listed are dropped.
                    allServers.forEach(s => { s.asset_name = s.asset && !s.asset.restricted ? s.asset.name : ''; });
                    const listed = new Set(allServers.map(s => s.vm_id));
                    [...vmSelected].forEach(k => { if (!listed.has(k)) vmSelected.delete(k); });
                    updateVmSelectBar();
                    if (vmAssetsReady) VmAssets.loadGoneNotice(document.getElementById('vmGoneNotice'), loadServers);
                    updateSummary(data.summary);
                    renderHyperv(data.hyperv || null);
                    estateData = data.estate || [];
                    if (document.getElementById('estatePanel').style.display !== 'none') renderEstate();
                    applyFilters();
                } else {
                    showEmptyState(window.t('asset-management.servers.load_error', { error: data.error }));
                }
            } catch (error) {
                console.error('Error loading servers:', error);
                showEmptyState(window.t('asset-management.servers.load_failed'));
            }
        }

        // ── #607: virtual machines -> assets ─────────────────────────────────
        const SERVERS_TENANCY = <?php echo json_encode($serversTenancy); ?>;
        let vmAssetsReady = false;
        const vmSelected = new Set();   // vm_id of every VM ticked (kept across filters and sorts)

        /** The Asset cell: a link to the asset, "In another company", or nothing yet. */
        function vmAssetCell(s) {
            const a = s.asset;
            if (!a) return '<span class="text-muted">-</span>';
            if (a.restricted) return `<span class="text-muted">${escapeHtml(window.t('asset-management.vm_assets.restricted'))}</span>`;
            return `<a class="vm-asset-link" href="../?asset_id=${Number(a.id)}">${escapeHtml(a.name)}</a>`
                + (a.tag ? `<span class="vm-asset-tag">${escapeHtml(a.tag)}</span>` : '')
                + (a.retired ? `<span class="vm-asset-tag">${escapeHtml(window.t('asset-management.vm_assets.retired_tag'))}</span>` : '');
        }
        function tickVm(box) {
            box.checked ? vmSelected.add(box.dataset.key) : vmSelected.delete(box.dataset.key);
            updateVmSelectBar(); syncTickAll();
        }
        /** Ticks or clears every VM the filters show - never ones hidden by a search. */
        function tickAllVms(on) {
            filteredServers.forEach(s => { on ? vmSelected.add(s.vm_id) : vmSelected.delete(s.vm_id); });
            document.querySelectorAll('.vm-tick').forEach(b => { b.checked = on; });
            updateVmSelectBar();
        }
        function syncTickAll() {
            const all = document.getElementById('vmTickAll');
            if (!all) return;
            all.disabled = !vmAssetsReady || !filteredServers.length;
            const n = filteredServers.filter(s => vmSelected.has(s.vm_id)).length;
            all.checked = n > 0 && n === filteredServers.length;
            all.indeterminate = n > 0 && n < filteredServers.length;
        }
        function clearVmSelection() { vmSelected.clear(); document.querySelectorAll('.vm-tick').forEach(b => { b.checked = false; }); updateVmSelectBar(); syncTickAll(); }
        function updateVmSelectBar() {
            const bar = document.getElementById('vmSelectBar');
            bar.hidden = vmSelected.size === 0;
            document.getElementById('vmSelectCount').textContent = vmSelected.size === 1
                ? window.t('asset-management.vm_assets.n_selected_one') : window.t('asset-management.vm_assets.n_selected', { n: vmSelected.size });
        }
        function openVmCreate(rows) {
            rows = rows || allServers.filter(s => vmSelected.has(s.vm_id));
            if (!rows.length) return;
            VmAssets.openCreate(rows, { tenancy: SERVERS_TENANCY, onDone: () => { clearVmSelection(); loadServers(); } });
        }

        function updateSummary(summary) {
            document.getElementById('totalVMs').textContent = summary.total_vms;
            document.getElementById('activeVMs').textContent = summary.active_vms;
            document.getElementById('offlineVMs').textContent = summary.offline_vms;
            document.getElementById('totalCPU').textContent = summary.total_cpu;
            document.getElementById('totalMemory').textContent = formatSize(summary.total_memory_gb);
            document.getElementById('totalDisk').textContent = formatSize(summary.total_disk_gb);
            document.getElementById('hostCount').textContent = summary.host_count;
            document.getElementById('clusterCount').textContent = summary.cluster_count;

            if (summary.last_synced) {
                document.getElementById('syncInfo').textContent = window.t('asset-management.servers.last_synced', { date: summary.last_synced });
            }
        }

        function formatSize(gb) {
            if (gb >= 1024) {
                return (gb / 1024).toFixed(1) + ' TB';
            }
            return Math.round(gb) + ' GB';
        }

        function applyFilters() {
            const search = document.getElementById('searchBox').value.toLowerCase();

            filteredServers = allServers.filter(s => {
                if (currentFilter !== 'all' && s.power_state !== currentFilter) return false;
                if (hostFilter && (s.source_name !== hostFilter.group || (hostFilter.vdc ? s.cluster : s.host) !== hostFilter.name || s.not_seen_since)) return false;
                if (search) {
                    return (s.name || '').toLowerCase().includes(search) ||
                           (s.ip_address || '').toLowerCase().includes(search) ||
                           (s.host || '').toLowerCase().includes(search) ||
                           (s.cluster || '').toLowerCase().includes(search) ||
                           (s.guest_os || '').toLowerCase().includes(search);
                }
                return true;
            });

            sortServers();
            renderTable();
        }

        function setFilter(filter) {
            currentFilter = filter;
            document.querySelectorAll('.filter-chip').forEach(chip => {
                chip.classList.toggle('active', chip.dataset.filter === filter);
            });
            applyFilters();
        }

        function sortTable(column) {
            if (currentSort.column === column) {
                currentSort.direction = currentSort.direction === 'asc' ? 'desc' : 'asc';
            } else {
                currentSort.column = column;
                currentSort.direction = 'asc';
            }

            // Update sort arrow UI
            document.querySelectorAll('.servers-table thead th').forEach(th => {
                th.classList.remove('sorted');
            });

            sortServers();
            renderTable();
        }

        function sortServers() {
            const col = currentSort.column;
            const dir = currentSort.direction === 'asc' ? 1 : -1;

            filteredServers.sort((a, b) => {
                let aVal = a[col] ?? '';
                let bVal = b[col] ?? '';

                // Numeric columns
                if (['num_cpu', 'memory_gb', 'hard_disk_size_gb'].includes(col)) {
                    return (parseFloat(aVal) - parseFloat(bVal)) * dir;
                }

                // String comparison
                return String(aVal).localeCompare(String(bVal)) * dir;
            });
        }

        function renderTable() {
            const tbody = document.getElementById('serversBody');

            if (filteredServers.length === 0) {
                if (allServers.length === 0) {
                    tbody.innerHTML = `
                        <tr><td colspan="12">
                            <div class="empty-state">
                                <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect>
                                    <rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect>
                                    <line x1="6" y1="6" x2="6.01" y2="6"></line>
                                    <line x1="6" y1="18" x2="6.01" y2="18"></line>
                                </svg>
                                <h3>${window.t('asset-management.servers.empty_heading')}</h3>
                                <p>${window.t('asset-management.servers.empty_body_hypervisors')}</p>
                            </div>
                        </td></tr>`;
                } else {
                    tbody.innerHTML = `<tr><td colspan="12" style="text-align: center; padding: 30px; color: #888;">${window.t('asset-management.servers.no_match')}</td></tr>`;
                }
                return;
            }

            tbody.innerHTML = filteredServers.map((s, i) => `
                <tr onclick="showDetail(${i})">
                    <td class="col-tick" onclick="event.stopPropagation()">${vmAssetsReady ? `<input type="checkbox" class="vm-tick" data-key="${escapeHtml(s.vm_id)}" ${vmSelected.has(s.vm_id) ? 'checked' : ''} onchange="tickVm(this)" aria-label="${escapeHtml(window.t('asset-management.vm_assets.select_vm', { name: s.name }))}">` : ''}</td>
                    <td><span class="server-name">${escapeHtml(s.name)}</span></td>
                    <td><span class="status-badge" style="background:${s.source === 'vcenter' || !s.source ? 'var(--surface-2)' : 'var(--accent-soft)'};color:${s.source === 'vcenter' || !s.source ? 'var(--text-muted)' : 'var(--accent)'};">${escapeHtml(s.source_name || 'vCenter')}</span></td>
                    <td>
                        <span class="status-badge ${s.power_state}">
                            <span class="status-dot ${s.power_state}"></span>
                            ${s.power_state === 'active' ? window.t('asset-management.servers.active') : window.t('asset-management.servers.offline')}
                        </span>
                    </td>
                    <td>${s.num_cpu || '-'}</td>
                    <td>${s.memory_gb ? parseFloat(s.memory_gb).toFixed(0) + ' GB' : '-'}</td>
                    <td>${s.hard_disk_size_gb ? formatSize(parseFloat(s.hard_disk_size_gb)) : '-'}</td>
                    <td><span class="mono ${s.ip_address ? '' : 'text-muted'}">${escapeHtml(s.ip_address || '-')}</span></td>
                    <td>${escapeHtml(s.host || '-')}</td>
                    <td>${escapeHtml(s.cluster || '-')}${hvVmFlags(s)}</td>
                    <td>${formatGuestOS(s.guest_os)}</td>
                    <td onclick="event.stopPropagation()">${vmAssetCell(s)}</td>
                </tr>
            `).join('');
            syncTickAll();
        }

        // ── Hyper-V (GH #199) ─────────────────────────────────────────────
        const HV = (k, p) => window.t('asset-management.hyperv.' + k, p);
        const hvWhen = s => s ? fmtDateTime(parseUTCDate(s)) : '-';
        let hvData = null;

        /** A VM's flags: highly available, and anything that says the data is not current. */
        function hvVmFlags(s) {
            if (s.source !== 'hyperv') return '';
            let out = '';
            if (s.highly_available === true) out += `<span class="hv-pill hv-ok hv-flag">${escapeHtml(HV('ha'))}</span>`;
            if (s.not_seen_since) out += `<div class="hv-sub">${escapeHtml(HV('not_seen', { when: hvWhen(s.not_seen_since) }))}</div>`;
            else if (s.not_confirmed_since) out += `<div class="hv-sub">${escapeHtml(HV('not_confirmed_since', { when: hvWhen(s.not_confirmed_since) }))}</div>`;
            return out;
        }

        function renderHyperv(h) {
            hvData = h;
            const panel = document.getElementById('hvPanel');
            if (!h || !h.connections.length) { panel.style.display = 'none'; return; }
            panel.style.display = '';
            document.getElementById('hvConnections').innerHTML = h.connections.map(c => {
                const cls = !c.active ? 'muted' : (c.freshness === 'on_time' ? 'ok' : (c.freshness === 'late' ? 'warn' : 'bad'));
                const word = !c.active ? HV('off') : HV(c.freshness);
                return `<div class="hv-conn"><strong>${escapeHtml(c.name)}</strong><span class="hv-pill hv-${cls}">${escapeHtml(word)}</span>
                    <span class="hv-sub">${c.last_report_at ? escapeHtml(HV('last_report', { when: hvWhen(c.last_report_at) })) + ' · ' : ''}${escapeHtml(HV('expected', { n: c.interval }))}</span>
                    ${c.last_summary ? `<span class="hv-sub">${escapeHtml(c.last_summary)}</span>` : ''}${hvSilence(c)}</div>`;
            }).join('');
            renderStorage(h.storage || []);
        }

        /** #296 review: an Overdue connection says, in words, how long it has been silent. */
        function hvSilence(c) {
            if (!c.active || c.freshness !== 'overdue' || c.silent_minutes === null || c.silent_minutes === undefined) return '';
            const text = c.silent_minutes >= 120 ? HV('silent_hours', { n: Math.floor(c.silent_minutes / 60) }) : HV('silent_minutes', { n: c.silent_minutes });
            return `<div class="hv-silent" role="status">${escapeHtml(text)}</div>`;
        }

        /** Shared storage is separate from VM disks: never add VHDX capacities to these totals. */
        function renderStorage(clusters) {
            const body = document.getElementById('hvStorage');
            if (!clusters.length) { body.innerHTML = `<div class="hv-sub">${escapeHtml(HV('storage_uncollected'))}</div>`; return; }
            const bytes = value => {
                if (value === null || value === undefined) return escapeHtml(HV('storage_unknown'));
                const n = Number(value);
                if (!Number.isFinite(n) || n < 0) return escapeHtml(HV('storage_unknown'));
                const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'];
                const unit = n === 0 ? 0 : Math.min(Math.floor(Math.log(n) / Math.log(1024)), units.length - 1);
                return (n / Math.pow(1024, unit)).toLocaleString(undefined, { maximumFractionDigits: 1 }) + ' ' + units[unit];
            };
            let connectionId = null;
            body.innerHTML = clusters.map(c => {
                let out = '';
                if (connectionId !== c.connection_id) {
                    connectionId = c.connection_id;
                    out += `<h3 class="storage-heading">${escapeHtml(HV('storage_title'))} · ${escapeHtml(c.connection_name)}</h3>`;
                }
                out += `<section class="storage-cluster"><strong>${escapeHtml(c.cluster_name || c.cluster_external_id)}</strong>`;
                if (c.read_error) {
                    out += `<div class="storage-read"><span class="hv-pill hv-warn">${escapeHtml(HV('storage_read_failed'))}</span>
                        <span class="hv-sub">${escapeHtml(hvWhen(c.last_attempted_at))} · ${escapeHtml(c.read_error)}</span></div>`;
                    // Failing more than once in a row: say for how long.
                    if (c.failed_runs > 1 && c.failing_since) {
                        out += `<div class="hv-silent" role="status">${escapeHtml(HV('storage_failing', { n: c.failed_runs, when: hvWhen(c.failing_since) }))}</div>`;
                    }
                } else if (!c.last_attempted_at) {
                    out += `<div class="hv-sub">${escapeHtml(HV('storage_uncollected'))}</div>`;
                }
                if (c.last_observed_at) {
                    out += `<div class="hv-sub">${escapeHtml(HV('storage_last_complete', { when: hvWhen(c.last_observed_at) }))}</div>`;
                }
                if (!c.volumes.length) {
                    if (c.last_observed_at && !c.read_error) out += `<div class="hv-sub">${escapeHtml(HV('storage_empty'))}</div>`;
                    return out + '</section>';
                }
                const label = escapeHtml(HV('storage_title') + ' · ' + (c.cluster_name || c.cluster_external_id));
                out += `<div class="storage-scroll" tabindex="0" role="region" aria-label="${label}"><table class="hv-table storage-table" aria-label="${label}">
                    <thead><tr>${['storage_volume', 'storage_filesystem', 'col_state', 'storage_coordinator', 'storage_total', 'storage_free', 'storage_used', 'storage_observed'].map((k, i) =>
                        `<th scope="col"${i >= 4 && i <= 6 ? ' class="storage-capacity"' : ''}>${escapeHtml(HV(k))}</th>`).join('')}</tr></thead><tbody>`;
                out += c.volumes.map(v => `<tr>
                    <td class="storage-name"><strong>${escapeHtml(v.name || v.volume_id)}</strong><div class="hv-sub">${escapeHtml(v.path || '-')}</div></td>
                    <td>${escapeHtml(v.filesystem || '-')}</td><td>${escapeHtml(v.state || HV('storage_unknown'))}</td>
                    <td>${escapeHtml(v.coordinator_node || '-')}</td>
                    <td class="storage-capacity">${bytes(v.total_bytes)}</td><td class="storage-capacity">${bytes(v.free_bytes)}</td><td class="storage-capacity">${bytes(v.used_bytes)}</td>
                    <td>${escapeHtml(hvWhen(v.last_seen_observed_at))}<div>${hvSeen(v)}</div></td></tr>`).join('');
                return out + '</tbody></table></div></section>';
            }).join('');
        }

        /* The Hosts and Clusters tiles open this: every source's clusters and hosts, with the
           VMs on each. Clicking a host lists only its VMs in the table. */
        function toggleEstate(open) {
            const panel = document.getElementById('estatePanel');
            const show = open === true || panel.style.display === 'none';
            panel.style.display = show ? '' : 'none';
            document.querySelectorAll('.summary-card.clickable').forEach(c => c.classList.toggle('open', show));
            if (show) { renderEstate(); panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
        }

        function renderEstate() {
            const S = (k, p) => window.t('asset-management.servers.' + k, p);
            const N = (k, n) => S(n === 1 ? k + '_one' : k, { n: n });
            const body = document.getElementById('estateBody');
            if (!estateData.length) { body.innerHTML = `<div class="hv-sub">${escapeHtml(S('estate_empty'))}</div>`; return; }
            const hostBtn = (g, x, vdc) => {
                const on = hostFilter && hostFilter.group === g.label && hostFilter.name === x.name && !!hostFilter.vdc === !!vdc;
                const gone = !!x.not_seen_since;
                return `<button type="button" class="estate-host${on ? ' active' : ''}${gone ? ' gone' : ''}" data-group="${escapeHtml(g.label)}" data-name="${escapeHtml(x.name)}" data-vdc="${vdc ? 1 : 0}">
                    <strong>${escapeHtml(x.name)}</strong>
                    <span class="hv-sub">${escapeHtml(N('n_vms', x.vms) + ', ' + S('n_running', { n: x.running }))}${x.state ? ' · ' + escapeHtml(x.state) : ''}</span>
                    ${x.identity_kind === 'name' ? `<span class="hv-pill hv-warn" title="${escapeHtml(window.t('asset-management.hyperv.identity_name_hint'))}">${escapeHtml(window.t('asset-management.hyperv.identity_name'))}</span>` : ''}
                    ${hvSeen(x)}</button>`;
            };
            body.innerHTML = estateData.map(g => {
                const hostTotal = g.clusters.reduce((n, c) => n + c.hosts.length, 0) + g.standalone.length;
                const counts = g.hosts_hidden ? N('n_vdcs', g.vdcs.length) : N('n_hosts', hostTotal) + ', ' + N('n_clusters', g.clusters.length);
                let out = `<div class="estate-group"><div class="estate-group-head"><span class="estate-src">${escapeHtml(g.label)}</span><span class="hv-sub">${escapeHtml(counts)}</span></div>`;
                out += g.clusters.map(c => {
                    const vms = c.hosts.reduce((n, x) => n + x.vms, 0);
                    return `<div class="estate-cluster"><div class="estate-cluster-head"><strong>${escapeHtml(c.name)}</strong>
                        <span class="hv-sub">${escapeHtml(N('n_hosts', c.hosts.length) + ', ' + N('n_vms', vms))}${c.quorum ? ' · ' + escapeHtml(window.t('asset-management.hyperv.col_quorum')) + ': ' + escapeHtml(c.quorum) : ''}</span>${hvSeen(c)}</div>
                        <div class="estate-hosts">${c.hosts.map(x => hostBtn(g, x, false)).join('')}</div></div>`;
                }).join('');
                if (g.standalone.length) {
                    out += `<div class="estate-cluster"><div class="estate-cluster-head"><strong>${escapeHtml(S('standalone'))}</strong></div>
                        <div class="estate-hosts">${g.standalone.map(x => hostBtn(g, x, false)).join('')}</div></div>`;
                }
                if (g.hosts_hidden) {
                    out += `<div class="estate-cluster"><div class="hv-sub">${escapeHtml(S('vcloud_hidden'))}</div>
                        <div class="estate-hosts">${g.vdcs.map(x => hostBtn(g, x, true)).join('')}</div></div>`;
                }
                return out + '</div>';
            }).join('');
            body.querySelectorAll('.estate-host').forEach(b => b.addEventListener('click', () => {
                const f = { group: b.dataset.group, name: b.dataset.name, vdc: b.dataset.vdc === '1' };
                const same = hostFilter && hostFilter.group === f.group && hostFilter.name === f.name && hostFilter.vdc === f.vdc;
                setHostFilter(same ? null : f);
            }));
        }

        function setHostFilter(f) {
            hostFilter = f;
            const chip = document.getElementById('hostChip');
            chip.style.display = f ? '' : 'none';
            if (f) chip.innerHTML = escapeHtml(window.t('asset-management.servers.' + (f.vdc ? 'filter_vdc' : 'filter_host'), { name: f.name })) + ' <span aria-hidden="true">&times;</span>';
            if (document.getElementById('estatePanel').style.display !== 'none') renderEstate();
            applyFilters();
        }

        function hvSeen(r) {
            if (r.not_seen_since) return `<span class="hv-pill hv-bad">${escapeHtml(HV('not_seen', { when: hvWhen(r.not_seen_since) }))}</span>`;
            if (r.not_confirmed_since) return `<span class="hv-pill hv-warn">${escapeHtml(HV('not_confirmed_since', { when: hvWhen(r.not_confirmed_since) }))}</span>`;
            return '';
        }

        function showEmptyState(message) {
            document.getElementById('serversBody').innerHTML = `
                <tr><td colspan="10" style="text-align: center; padding: 30px; color: #888;">${escapeHtml(message)}</td></tr>`;
        }

        function formatGuestOS(os) {
            if (!os) return '-';
            // Make vCenter guest OS identifiers more readable
            return escapeHtml(os
                .replace(/_/g, ' ')
                .replace(/GUEST$/, '')
                .replace(/^OTHER /, '')
                .trim()
            );
        }

        /**
         * "Sync hypervisors": every source at once. vCenter first (its one configured
         * server), then every active Proxmox and Director server (sync_hypervisors.php).
         * One source failing does not stop the others; the message lists each result.
         */
        async function syncVCenter() {
            const btn = document.getElementById('syncBtn');
            const msgEl = document.getElementById('syncMessage');
            btn.disabled = true;
            btn.classList.add('syncing');

            msgEl.className = 'sync-message';
            msgEl.style.display = 'none';

            const lines = [];
            let anyFailed = false;

            try {
                // vCenter first. An install with no vCenter at all says so in
                // not_configured, and that is not a failure when other sources
                // exist - the PR showed a red "not configured" on every sync of a
                // Proxmox-only install.
                // POST: the sync writes server records, so the endpoint refuses a GET (csrf.php).
                const vc = await fetch(API_BASE + 'get_vcenter.php', { method: 'POST' }).then(r => r.json()).catch(() => ({ success: false }));
                const vcNotConfigured = !vc.success && vc.not_configured;
                if (vc.success) {
                    lines.push('vCenter: ' + vc.message);
                } else if (!vcNotConfigured) {
                    anyFailed = true;
                    lines.push('vCenter: ' + (vc.error || window.t('asset-management.servers.sync_no_connect')));
                    // GH #445: the sync only knows the step that failed; the Test explains it.
                    lines.push(window.t('asset-management.servers.sync_vcenter_test_hint'));
                }

                // Then every active Proxmox and Director server, in one call on
                // module access - see api/assets/sync_hypervisors.php for why it is
                // not the per-server settings endpoints.
                const hv = await fetch(API_BASE + 'sync_hypervisors.php', { method: 'POST' })
                    .then(r => r.json()).catch(() => ({ success: false }));
                if (hv.success) {
                    for (const r of hv.results) {
                        if (r.status !== 'ok') anyFailed = true;
                        lines.push((r.source === 'proxmox' ? 'Proxmox ' : 'vCloud ') + r.name + ': ' + r.message);
                    }
                } else {
                    anyFailed = true;
                    lines.push(hv.error || window.t('asset-management.servers.sync_no_connect'));
                }
                if (!lines.length && vcNotConfigured) {
                    anyFailed = true;
                    lines.push('vCenter: ' + vc.error);   // nothing is set up at all: say so
                }
                if (!lines.length) {
                    lines.push(window.t('asset-management.servers.sync_none'));
                }

                msgEl.innerHTML = lines.map(l => escapeHtml(l)).join('<br>');
                msgEl.className = 'sync-message ' + (anyFailed ? 'error' : 'success');
                loadServers(); // Refresh the table
            } catch (error) {
                console.error('Sync error:', error);
                msgEl.textContent = window.t('asset-management.servers.sync_no_connect');
                msgEl.className = 'sync-message error';
            }

            btn.disabled = false;
            btn.classList.remove('syncing');

            // Auto-hide success message after 5 seconds
            setTimeout(() => {
                if (msgEl.classList.contains('success')) {
                    msgEl.style.display = 'none';
                }
            }, 5000);
        }

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function showDetail(index) {
            const s = filteredServers[index];
            if (!s) return;

            // Title
            document.getElementById('detailTitle').innerHTML = `
                <h2>${escapeHtml(s.name)}</h2>
                <span class="status-badge ${s.power_state}">
                    <span class="status-dot ${s.power_state}"></span>
                    ${s.power_state === 'active' ? 'Active' : 'Offline'}
                </span>`;

            let raw = null;
            try { raw = s.raw_data ? JSON.parse(s.raw_data) : null; } catch(e) {}

            let html = '';

            // Overview section
            html += `<div class="detail-section">
                <h3>${window.t('asset-management.servers.overview')}</h3>
                <div class="detail-grid">
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.vm_id')}</span><span class="value">${escapeHtml(s.vm_id)}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.col_guest_os')}</span><span class="value">${escapeHtml(s.guest_os || '-')}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.vcpus')}</span><span class="value">${s.num_cpu || '-'}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.col_memory')}</span><span class="value">${s.memory_gb ? parseFloat(s.memory_gb).toFixed(0) + ' GB' : '-'}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.col_storage')}</span><span class="value">${s.hard_disk_size_gb ? formatSize(parseFloat(s.hard_disk_size_gb)) : '-'}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.col_ip')}</span><span class="value">${escapeHtml(s.ip_address || '-')}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.esxi_host')}</span><span class="value">${escapeHtml(s.host || '-')}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.col_cluster')}</span><span class="value">${escapeHtml(s.cluster || '-')}</span></div>
                    <div class="detail-item"><span class="label">${window.t('asset-management.servers.last_synced_label')}</span><span class="value">${escapeHtml(s.last_synced || '-')}</span></div>
                    ${vmAssetsReady ? `<div class="detail-item"><span class="label">${escapeHtml(window.t('asset-management.vm_assets.col_asset'))}</span><span class="value">${s.asset ? vmAssetCell(s)
                        : `<button type="button" class="btn btn-primary" onclick="closeDetail(); openVmCreate([filteredServers[${index}]])">${escapeHtml(window.t('asset-management.vm_assets.detail_create'))}</button>`}</span></div>` : ''}
                </div>
            </div>`;

            if (raw) {
                // Guest Identity
                if (raw.guest_identity) {
                    const gi = raw.guest_identity;
                    html += `<div class="detail-section">
                        <h3>${window.t('asset-management.servers.guest_identity')}</h3>
                        <div class="detail-grid">
                            ${detailItem(window.t('asset-management.servers.full_name'), gi.full_name?.default_message)}
                            ${detailItem(window.t('asset-management.servers.host_name'), gi.host_name)}
                            ${detailItem(window.t('asset-management.servers.col_ip'), gi.ip_address)}
                            ${detailItem(window.t('asset-management.servers.os_family'), gi.family)}
                            ${detailItem(window.t('asset-management.servers.tools_version'), gi.tools_version)}
                        </div>
                    </div>`;
                }

                // Disks from detail
                const detail = raw.vm_detail;
                if (detail?.disks) {
                    html += `<div class="detail-section"><h3>${window.t('asset-management.servers.disks')}</h3><table class="detail-disks-table"><thead><tr><th>${window.t('asset-management.servers.disk')}</th><th>${window.t('asset-management.servers.label')}</th><th>${window.t('asset-management.servers.capacity')}</th><th>${window.t('asset-management.servers.type')}</th><th>${window.t('asset-management.servers.backing')}</th></tr></thead><tbody>`;
                    for (const [key, disk] of Object.entries(detail.disks)) {
                        const d = disk.value || disk;
                        const cap = d.capacity ? formatSize(d.capacity / (1024*1024*1024)) : '-';
                        const label = d.label || key;
                        const type = d.type || '-';
                        const backing = d.backing?.type || '-';
                        html += `<tr><td>${escapeHtml(key)}</td><td>${escapeHtml(label)}</td><td>${cap}</td><td>${escapeHtml(type)}</td><td>${escapeHtml(backing)}</td></tr>`;
                    }
                    html += '</tbody></table></div>';
                }

                // NICs from detail
                if (detail?.nics) {
                    html += `<div class="detail-section"><h3>${window.t('asset-management.servers.network_adapters')}</h3><table class="detail-nics-table"><thead><tr><th>${window.t('asset-management.servers.nic')}</th><th>${window.t('asset-management.servers.label')}</th><th>${window.t('asset-management.servers.type')}</th><th>${window.t('asset-management.servers.mac_address')}</th><th>${window.t('asset-management.servers.state')}</th><th>${window.t('asset-management.servers.network')}</th></tr></thead><tbody>`;
                    for (const [key, nic] of Object.entries(detail.nics)) {
                        const n = nic.value || nic;
                        html += `<tr><td>${escapeHtml(key)}</td><td>${escapeHtml(n.label || '-')}</td><td>${escapeHtml(n.type || '-')}</td><td style="font-family:monospace">${escapeHtml(n.mac_address || '-')}</td><td>${escapeHtml(n.state || '-')}</td><td>${escapeHtml(n.backing?.network_name || n.backing?.network || '-')}</td></tr>`;
                    }
                    html += '</tbody></table></div>';
                }

                // Guest networking interfaces
                if (raw.guest_networking && Array.isArray(raw.guest_networking)) {
                    html += `<div class="detail-section"><h3>${window.t('asset-management.servers.guest_network_interfaces')}</h3><table class="detail-nics-table"><thead><tr><th>${window.t('asset-management.servers.nic')}</th><th>${window.t('asset-management.servers.mac_address')}</th><th>${window.t('asset-management.servers.ip_addresses')}</th></tr></thead><tbody>`;
                    raw.guest_networking.forEach((iface, i) => {
                        const ips = (iface.ip?.ip_addresses || []).map(a => a.ip_address).join(', ') || '-';
                        html += `<tr><td>${window.t('asset-management.servers.nic')} ${i}</td><td style="font-family:monospace">${escapeHtml(iface.mac_address || '-')}</td><td style="font-family:monospace">${escapeHtml(ips)}</td></tr>`;
                    });
                    html += '</tbody></table></div>';
                }

                // Guest local filesystem
                if (raw.guest_local_filesystem) {
                    const fs = raw.guest_local_filesystem;
                    const entries = Array.isArray(fs) ? fs : Object.entries(fs).map(([k,v]) => ({key: k, ...(v.value || v)}));
                    if (entries.length > 0) {
                        html += `<div class="detail-section"><h3>${window.t('asset-management.servers.filesystems')}</h3><table class="detail-disks-table"><thead><tr><th>${window.t('asset-management.servers.drive')}</th><th>${window.t('asset-management.servers.capacity')}</th><th>${window.t('asset-management.servers.free_space')}</th></tr></thead><tbody>`;
                        entries.forEach(f => {
                            const key = f.key || '';
                            const cap = f.capacity ? formatSize(f.capacity / (1024*1024*1024)) : '-';
                            const free = f.free_space ? formatSize(f.free_space / (1024*1024*1024)) : '-';
                            html += `<tr><td>${escapeHtml(key)}</td><td>${cap}</td><td>${free}</td></tr>`;
                        });
                        html += '</tbody></table></div>';
                    }
                }

                // Hardware detail
                if (detail?.hardware) {
                    html += `<div class="detail-section">
                        <h3>${window.t('asset-management.servers.hardware')}</h3>
                        <div class="detail-grid">
                            ${detailItem(window.t('asset-management.servers.hardware_version'), detail.hardware.version)}
                            ${detailItem(window.t('asset-management.servers.upgrade_policy'), detail.hardware.upgrade_policy)}
                            ${detailItem(window.t('asset-management.servers.upgrade_status'), detail.hardware.upgrade_status)}
                        </div>
                    </div>`;
                }

                // Boot config
                if (detail?.boot) {
                    html += `<div class="detail-section">
                        <h3>${window.t('asset-management.servers.boot_configuration')}</h3>
                        <div class="detail-grid">
                            ${detailItem(window.t('asset-management.servers.boot_type'), detail.boot.type)}
                            ${detailItem(window.t('asset-management.servers.efi_legacy_boot'), detail.boot.efi_legacy_boot)}
                            ${detailItem(window.t('asset-management.servers.network_protocol'), detail.boot.network_protocol)}
                            ${detailItem(window.t('asset-management.servers.boot_delay'), detail.boot.delay ? detail.boot.delay + 'ms' : null)}
                            ${detailItem(window.t('asset-management.servers.enter_setup'), detail.boot.enter_setup_mode)}
                            ${detailItem(window.t('asset-management.servers.retry'), detail.boot.retry)}
                            ${detailItem(window.t('asset-management.servers.retry_delay'), detail.boot.retry_delay ? detail.boot.retry_delay + 'ms' : null)}
                        </div>
                    </div>`;
                }

                // Raw JSON toggle
                html += `<div class="detail-section raw-section">
                    <button class="raw-toggle" onclick="toggleRawJson()">${window.t('asset-management.servers.show_raw_json')}</button>
                    <div class="raw-json" id="rawJsonBlock">${syntaxHighlight(JSON.stringify(raw, null, 2))}</div>
                </div>`;
            }

            document.getElementById('detailBody').innerHTML = html;
            document.getElementById('detailOverlay').classList.add('open');
        }

        function closeDetail() {
            document.getElementById('detailOverlay').classList.remove('open');
        }

        function detailItem(label, value) {
            if (value === undefined || value === null || value === '') return '';
            return `<div class="detail-item"><span class="label">${escapeHtml(label)}</span><span class="value">${escapeHtml(String(value))}</span></div>`;
        }

        function toggleRawJson() {
            document.getElementById('rawJsonBlock').classList.toggle('open');
        }

        function syntaxHighlight(json) {
            json = escapeHtml(json);
            return json.replace(/("(\\u[a-zA-Z0-9]{4}|\\[^u]|[^\\"])*"(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d*)?(?:[eE][+\-]?\d+)?)/g, function(match) {
                let cls = 'json-number';
                if (/^"/.test(match)) {
                    cls = /:$/.test(match) ? 'json-key' : 'json-string';
                } else if (/true|false/.test(match)) {
                    cls = 'json-bool';
                } else if (/null/.test(match)) {
                    cls = 'json-null';
                }
                return '<span class="' + cls + '">' + match + '</span>';
            });
        }

        // Close on Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeDetail();
        });
    </script>
    <?php /* Loaded last so it can wrap this page's globals; inert on desktop. */ ?>
    <script src="../../assets/js/vm-assets.js?v=1"></script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
