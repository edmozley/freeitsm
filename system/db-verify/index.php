<?php
/**
 * System - Database Verification
 * Checks all tables and columns exist, creates any that are missing.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
I18n::initFromSession();
Tz::init();

$current_page = 'db-verify';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

// Auth check before any HTML output (prevents "headers already sent")
if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . $path_prefix . 'auth/login.php');
    exit;
}

// Page health (Debug Tools D019, GH #222): the last time every page's scripts were
// checked. A perfect database says nothing about whether a page's script can be
// read, so after an upgrade this page points at that check too. Read defensively:
// this page must work on a database that is missing tables - it is the page that
// creates them.
require_once '../../includes/version.php';
$phLast = null;
try {
    require_once '../../includes/functions.php';
    $phStmt = connectToDatabase()->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'page_health_last'");
    $phStmt->execute();
    $phRaw = $phStmt->fetchColumn();
    if ($phRaw !== false) $phLast = json_decode((string) $phRaw, true);
} catch (Throwable $e) { $phLast = null; }
$phWhen = '';
if ($phLast && !empty($phLast['ran_at'])) {
    try {
        $phWhen = (new DateTime($phLast['ran_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(Tz::current()))->format('j M Y H:i');
    } catch (Throwable $e) { $phWhen = $phLast['ran_at']; }
}
$phState = !$phLast ? 'never' : (($phLast['version'] ?? '') !== freeitsmVersion() ? 'stale' : (!empty($phLast['problems']) ? 'problems' : 'clear'));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.db_verify.heading'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        /* System module accent (blue-grey) */
        body {
            /* System is the FIRST module whose DARK accent is a LIGHT colour (#90a4ae).
               inbox.css renders .btn-primary/.add-btn as background:var(--accent) +
               color:var(--on-accent) — and the global --on-accent stays WHITE in dark.
               So pinning --accent alone would put white text on a light button. Pin
               --on-accent too: it flips to near-black in dark. */
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }

        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */
        .db-verify-container {
            height: calc(100vh - 48px);
            overflow-y: auto;
        }

        .verify-btn {
            background: var(--sys-accent, #546e7a);
            color: var(--sys-on-accent, #fff);
            border: none;
            padding: var(--space-3, 12px) var(--space-6, 24px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 500;
            cursor: pointer;
            transition: background 0.2s;
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
        }

        .verify-btn:hover { background: var(--sys-accent-hover, #37474f); }
        .verify-btn:disabled { background: #999; color: #fff; cursor: not-allowed; }

        .verify-actions { display: flex; gap: 10px; align-items: center; }

        /* Secondary to the run button: the safe action should be easy to reach
           without competing with the one people came here to press. */
        .preview-btn {
            background: transparent;
            color: var(--sys-accent, #546e7a);
            border: 1px solid var(--border, #d5dbe1);
            padding: var(--space-3, 12px) var(--space-5, 20px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 500;
            cursor: pointer;
            transition: background 0.2s, border-color 0.2s;
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
        }
        .preview-btn:hover { background: var(--hover-bg, #f0f3f5); border-color: var(--sys-accent, #546e7a); }
        .preview-btn:disabled { color: #999; cursor: not-allowed; }

        .backup-notice {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin: 0 0 var(--space-5, 20px);
            padding: var(--space-3, 12px) var(--space-4, 16px);
            border-radius: var(--radius-md, 6px);
            background: var(--warn-bg, #fff8e1);
            border: 1px solid var(--warn-border, #ffe0a3);
            color: var(--warn-text, #6d4c00);
            font-size: var(--font-size-md, 13px);
            line-height: 1.5;
        }
        .backup-notice svg { flex: 0 0 auto; margin-top: 1px; }

        /* Page health pointer (D019). Green when the last check is clear and current,
           red when it found problems, neutral when never run or run before an upgrade. */
        .ph-note {
            display: flex; align-items: center; gap: 10px;
            margin: -8px 0 var(--space-5, 20px); padding: 10px var(--space-4, 16px); border-radius: var(--radius-md, 6px);
            background: var(--surface-2, #f7f8fa); border: 1px solid var(--border-soft, #e6e9ed);
            font-size: var(--font-size-md, 13px); color: var(--text-muted, #555);
        }
        .ph-note__dot { width: 10px; height: 10px; border-radius: 50%; flex: 0 0 auto; background: var(--sys-accent, #546e7a); }
        .ph-note--clear .ph-note__dot { background: #2e7d32; }
        .ph-note--problems { border-color: #f5c6cb; }
        .ph-note--problems .ph-note__dot { background: #c62828; }
        .ph-note__text { flex: 1; }
        .ph-note__link { white-space: nowrap; font-weight: 600; color: var(--sys-accent, #546e7a); text-decoration: none; }
        .ph-note__link:hover { text-decoration: underline; }
        [data-theme-mode="dark"] .ph-note--problems { border-color: #6b2b30; }

        .preview-panel {
            border: 1px solid var(--border, #d5dbe1);
            border-radius: var(--radius-lg, 8px);
            padding: 18px var(--space-5, 20px);
            margin-bottom: var(--space-5, 20px);
            background: var(--card-bg, #fff);
        }
        .preview-panel h3 { margin: 0 0 var(--space-1, 4px); font-size: var(--font-size-xl, 16px); }
        .preview-readonly { font-size: var(--font-size-sm, 12px); color: var(--text-faint, #78868f); margin-bottom: 14px; }
        .preview-line { font-size: var(--font-size-md, 13px); padding: var(--space-1, 4px) 0; }
        .preview-drops {
            margin-top: 14px;
            border: 1px solid var(--danger-border, #f3c2c2);
            background: var(--danger-bg, #fdf1f1);
            color: var(--danger-text, #8a2b2b);
            border-radius: var(--radius-md, 6px);
            padding: var(--space-3, 12px) 14px;
            font-size: var(--font-size-md, 13px);
        }
        .preview-drops ul { margin: var(--space-2, 8px) 0 0; padding-left: 18px; }
        .preview-drops li { margin-bottom: 6px; line-height: 1.45; }
        .preview-safe { margin-top: var(--space-3, 12px); font-size: var(--font-size-md, 13px); color: var(--ok-text, #2e7d32); }

        .results-summary {
            display: flex;
            gap: 15px;
            margin-bottom: var(--space-5, 20px);
        }

        .summary-card {
            flex: 1;
            padding: var(--space-4, 16px) var(--space-5, 20px);
            border-radius: var(--radius-lg, 8px);
            text-align: center;
        }

        .summary-card .count {
            font-size: 28px;
            font-weight: 700;
            display: block;
        }

        .summary-card .label {
            font-size: var(--font-size-sm, 12px);
            text-transform: uppercase;
            margin-top: var(--space-1, 4px);
            display: block;
        }

        .summary-ok { background: #d4edda; color: #155724; }
        .summary-created { background: #fff3cd; color: #856404; }
        .summary-updated { background: #cce5ff; color: #004085; }
        .summary-error { background: #f8d7da; color: #721c24; }
        .summary-warning { background: #fff3cd; color: #7a5b00; }

        /* A summary card with a non-zero count doubles as a filter for that
           status; the active one gets a ring in its own semantic colour. */
        .summary-card.clickable { cursor: pointer; transition: transform 0.12s, box-shadow 0.12s; }
        .summary-card.clickable:hover { transform: translateY(-1px); box-shadow: 0 3px 10px var(--shadow, rgba(0,0,0,0.15)); }
        .summary-card.selected { box-shadow: 0 0 0 2px currentColor inset; }
        .summary-card.is-empty { opacity: 0.6; }

        .results-table {
            width: 100%;
            border-collapse: collapse;
            background: var(--surface, #fff);
            color: var(--text, #333);
            border-radius: var(--radius-lg, 8px);
            overflow: hidden;
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
        }

        .results-table th {
            background: var(--surface-3, #f8f9fa);
            padding: var(--space-3, 12px) var(--space-4, 16px);
            text-align: left;
            font-size: var(--font-size-sm, 12px);
            text-transform: uppercase;
            color: var(--text-muted, #666);
            border-bottom: 2px solid var(--border, #e0e0e0);
        }

        .results-table td {
            padding: 10px var(--space-4, 16px);
            border-bottom: 1px solid var(--border-soft, #f0f0f0);
            font-size: var(--font-size-lg, 14px);
        }

        .results-table tr:last-child td { border-bottom: none; }

        .status-pill {
            display: inline-block;
            padding: 3px var(--space-3, 12px);
            border-radius: 12px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
        }

        .status-pill.ok { background: #d4edda; color: #155724; }
        .status-pill.created { background: #fff3cd; color: #856404; }
        .status-pill.updated { background: #cce5ff; color: #004085; }
        .status-pill.error { background: #f8d7da; color: #721c24; }
        .status-pill.pending { background: #ffe0b2; color: #8a4b00; }
        /* 'warning' has been in the payload since the mailbox checks and never
           had a pill of its own, so it rendered as bare text beside styled
           neighbours and read as unfinished. */
        .status-pill.warning { background: #fff3cd; color: #7a5b00; }

        .detail-text { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); }

        .fix-btn {
            margin-left: 10px;
            background: #8a4b00;
            color: #fff;
            border: none;
            padding: 5px 14px;
            border-radius: 5px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
        }
        .fix-btn:hover { background: #6d3b00; }
        .fix-btn:disabled { background: #bbb; cursor: not-allowed; }

        .placeholder-msg {
            text-align: center;
            padding: 60px var(--space-5, 20px);
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
            color: var(--text-dim, #888);
        }

        .placeholder-msg svg { color: #ccc; margin-bottom: 15px; }
        .placeholder-msg p { margin: 0; font-size: var(--font-size-lg, 14px); }

        /* The error variant of the placeholder (set inline from JS). */
        .placeholder-msg.is-error { color: #d13438; }

        .spinner-inline {
            display: inline-block;
            width: 16px;
            height: 16px;
            border: 2px solid rgba(255,255,255,0.3);
            border-top-color: currentColor; /* follows --sys-on-accent on the button */
            border-radius: 50%;
            animation: spin 0.6s linear infinite;
        }

        @keyframes spin { to { transform: rotate(360deg); } }

        /* ---- Dark mode overrides ----------------------------------------
           The result states (ok / created / updated / error / pending) are DATA:
           the green / amber / blue / red / orange hues are kept, but the pale
           wash is sunk and the saturated text lifted so they don't glow. */
        [data-theme-mode="dark"] .verify-btn:disabled { background: #3a4048; color: var(--text-faint, #999); }
        [data-theme-mode="dark"] .spinner-inline { border-color: rgba(0,0,0,0.2); border-top-color: currentColor; }
        [data-theme-mode="dark"] .placeholder-msg svg { color: var(--border, #3a4048); }
        [data-theme-mode="dark"] .placeholder-msg.is-error { color: var(--danger-text, #fca5a5); }

        [data-theme-mode="dark"] .summary-ok,
        [data-theme-mode="dark"] .status-pill.ok { background: #16331f; color: #86efac; }
        [data-theme-mode="dark"] .summary-created,
        [data-theme-mode="dark"] .status-pill.created { background: #3a2e12; color: #fcd34d; }
        [data-theme-mode="dark"] .summary-updated,
        [data-theme-mode="dark"] .status-pill.updated { background: #16293f; color: #93c5fd; }
        [data-theme-mode="dark"] .summary-error,
        [data-theme-mode="dark"] .status-pill.error { background: #3a1a1d; color: #fca5a5; }
        [data-theme-mode="dark"] .status-pill.pending { background: #3d2a10; color: #ffcc80; }
        [data-theme-mode="dark"] .status-pill.warning { background: #3a2e12; color: #fcd34d; }

        [data-theme-mode="dark"] .fix-btn { background: #b26500; color: #fff; }
        [data-theme-mode="dark"] .fix-btn:hover { background: #8a4b00; }
        [data-theme-mode="dark"] .fix-btn:disabled { background: #4a505a; color: var(--text-faint, #999); }

        /* ---- Toolbar: search + module filter ---------------------------- */
        .verify-toolbar {
            display: flex;
            align-items: center;
            gap: var(--space-3, 12px);
            flex-wrap: wrap;
            margin-bottom: var(--space-4, 16px);
        }
        .verify-toolbar input[type="search"],
        .verify-toolbar select {
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border: 1px solid var(--border, #e0e0e0);
            border-radius: var(--radius-md, 6px);
            background: var(--surface, #fff);
            color: var(--text, #333);
            font-size: var(--font-size-md, 13px);
        }
        .verify-toolbar input[type="search"] { min-width: 220px; flex: 0 1 260px; }
        .verify-toolbar select { min-width: 160px; }
        .verify-toolbar .toolbar-count {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            margin-left: auto;
        }

        /* ---- Card grid -------------------------------------------------- */
        .card-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(148px, 1fr));
            gap: 10px;
        }
        .tcard {
            background: var(--surface, #fff);
            border: 1px solid var(--border, #e0e0e0);
            border-radius: 7px;
            padding: 10px var(--space-3, 12px);
            cursor: pointer;
            transition: box-shadow 0.15s, transform 0.15s;
            display: flex;
            flex-direction: column;
            gap: var(--space-2, 8px);
            min-height: 62px;
        }
        .tcard:hover {
            box-shadow: 0 3px 10px var(--shadow, rgba(0,0,0,0.12));
            transform: translateY(-1px);
        }
        .tcard.is-hidden { display: none; }
        .tcard-name {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: var(--font-size-sm, 12px);
            line-height: 1.35;
            color: var(--text, #333);
            word-break: break-word;
        }
        .tcard-foot {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            margin-top: auto;
        }
        .tcard-mod {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            min-width: 0;
            font-size: var(--font-size-xs, 11px);
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: var(--text-dim, #999);
        }
        .tcard-mod .mod-label {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        /* Module colour as a small solid swatch — reads the same on any card
           background or theme, unlike a thin edge stripe that vanishes for the
           muted module accents (System's grey-blue, etc.). */
        .tcard-swatch {
            width: 9px; height: 9px;
            border-radius: 2px;
            flex: 0 0 auto;
            background: var(--mod-color, #90a4ae);
        }
        .tcard-dot {
            width: 9px; height: 9px;
            border-radius: 50%;
            flex: 0 0 auto;
            background: #7cb342;
        }
        .tcard-dot.ok { background: #2e9e44; }
        .tcard-dot.created { background: #d69e00; }
        .tcard-dot.updated { background: #1a73e8; }
        .tcard-dot.error { background: #d13438; }
        .tcard-dot.pending { background: #e8871e; }
        /* Without this a warning card fell through to the base colour, which
           is GREEN - so the four mailbox warnings that predate this looked
           exactly like OK at a glance. */
        .tcard-dot.warning { background: #e0a800; }
        .tcard.has-fix { border-color: #e8871e; }
        .tcard .fix-flag {
            font-size: var(--font-size-xs, 11px); font-weight: 700; color: #8a4b00;
        }
        [data-theme-mode="dark"] .tcard-dot.ok { background: #4ade80; }
        [data-theme-mode="dark"] .tcard-dot.created { background: #fcd34d; }
        [data-theme-mode="dark"] .tcard-dot.updated { background: #93c5fd; }
        [data-theme-mode="dark"] .tcard-dot.error { background: #fca5a5; }
        [data-theme-mode="dark"] .tcard-dot.pending { background: #ffcc80; }
        [data-theme-mode="dark"] .tcard-dot.warning { background: #fcd34d; }
        [data-theme-mode="dark"] .tcard .fix-flag { color: #ffcc80; }

        .grid-empty {
            grid-column: 1 / -1;
            text-align: center;
            padding: 40px var(--space-5, 20px);
            color: var(--text-dim, #888);
            font-size: var(--font-size-lg, 14px);
        }

        /* ---- Detail modal ----------------------------------------------- */
        .detail-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.45);
            display: none;
            align-items: flex-start;
            justify-content: center;
            padding: 40px var(--space-5, 20px);
            z-index: 1000;
            overflow-y: auto;
        }
        .detail-overlay.open { display: flex; }
        /* The box, head, close and body are the shared .sys-modal (system-page.css). */
        .detail-title {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            word-break: break-word;
        }
        .detail-head-meta { display: flex; align-items: center; gap: 10px; }
        .detail-section { margin-bottom: 22px; }
        .detail-section:last-child { margin-bottom: 0; }
        .detail-section h4 {
            margin: 0 0 10px 0;
            font-size: var(--font-size-sm, 12px);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--text-muted, #666);
        }
        .detail-tbl { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .detail-tbl th {
            text-align: left; padding: 6px 10px;
            border-bottom: 1px solid var(--border, #e0e0e0);
            color: var(--text-muted, #666); font-weight: 600;
        }
        .detail-tbl td {
            padding: 6px 10px;
            border-bottom: 1px solid var(--border-soft, #f0f0f0);
            vertical-align: top;
        }
        .detail-tbl tr:last-child td { border-bottom: none; }
        .detail-tbl code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: var(--font-size-sm, 12px);
        }
        .kbadge {
            display: inline-block;
            font-size: var(--font-size-xs, 11px); font-weight: 700;
            padding: 1px 6px; border-radius: var(--radius-sm, 4px);
            background: var(--surface-3, #eef1f4); color: var(--text-muted, #555);
            margin-left: var(--space-1, 4px);
        }
        .kbadge.pri { background: #fff3cd; color: #856404; }
        .kbadge.uni { background: #cce5ff; color: #004085; }
        .detail-empty { font-size: var(--font-size-md, 13px); color: var(--text-dim, #999); font-style: italic; }
        .detail-loading { text-align: center; padding: 30px; color: var(--text-dim, #888); }
        .detail-fixbar {
            margin-top: var(--space-1, 4px); padding: var(--space-3, 12px) var(--space-4, 16px);
            background: #fff8ef; border: 1px solid #ffd9a8; border-radius: 7px;
            display: flex; align-items: center; justify-content: space-between; gap: var(--space-3, 12px);
            font-size: var(--font-size-md, 13px); color: #8a4b00;
        }
        [data-theme-mode="dark"] .detail-fixbar { background: #2e2410; border-color: #4a3a18; color: #ffcc80; }
        [data-theme-mode="dark"] .kbadge.pri { background: #3a2e12; color: #fcd34d; }
        [data-theme-mode="dark"] .kbadge.uni { background: #16293f; color: #93c5fd; }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="system" data-mobile-page="db-verify">
    <?php include '../includes/header.php'; ?>

    <div class="db-verify-container sys-page">
        <div class="sys-page-head">
            <div>
                <h1 class="sys-title"><?php echo htmlspecialchars(t('system.db_verify.heading')); ?></h1>
                <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.db_verify.intro')); ?></p>
            </div>
            <div class="verify-actions sys-actions">
                <button class="preview-btn" id="previewBtn" onclick="runPreview()">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                        <circle cx="12" cy="12" r="3"></circle>
                    </svg>
                    <?php echo htmlspecialchars(t('system.db_verify.preview')); ?>
                </button>
                <button class="verify-btn" id="verifyBtn" onclick="runVerification()">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <?php echo htmlspecialchars(t('system.db_verify.run')); ?>
                </button>
            </div>
        </div>

        <!-- Verification is not read-only: it can DROP columns. The page said
             nothing about that, and the endpoint's own comment claimed the
             opposite, so an administrator had no reason to take a backup. -->
        <div class="backup-notice">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                <line x1="12" y1="9" x2="12" y2="13"></line>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <span><?php echo htmlspecialchars(t('system.db_verify.backup_notice')); ?></span>
        </div>

        <?php /* GH #222: the other half of "is this upgrade healthy?" - Debug Tools D019. */ ?>
        <div class="ph-note ph-note--<?php echo $phState; ?>">
            <span class="ph-note__dot" aria-hidden="true"></span>
            <span class="ph-note__text"><?php
                // The strings carry <strong> and nothing typed by anyone: {when}, {n} and
                // {version} are escaped before they go in.
                $phParams = ['when' => htmlspecialchars($phWhen), 'n' => (int) ($phLast['problems'] ?? 0), 'version' => htmlspecialchars((string) ($phLast['version'] ?? ''))];
                echo t('system.db_verify.ph_' . $phState, $phParams);
            ?></span>
            <a class="ph-note__link" href="../debug-tools/d019/"><?php echo htmlspecialchars(t('system.db_verify.ph_link')); ?> &rarr;</a>
        </div>

        <div id="summaryArea"></div>
        <div id="toolbarArea"></div>
        <div id="resultsArea">
            <div class="placeholder-msg">
                <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                    <ellipse cx="12" cy="5" rx="9" ry="3"></ellipse>
                    <path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"></path>
                    <path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"></path>
                </svg>
                <p><?php echo htmlspecialchars(t('system.db_verify.placeholder')); ?></p>
            </div>
        </div>
    </div>

    <!-- Table detail modal (live structure, populated on card click) -->
    <div class="detail-overlay" id="detailOverlay" onclick="if(event.target===this)closeDetail()">
        <div class="detail-modal sys-modal sys-modal-wide" role="dialog" aria-modal="true">
            <div class="detail-head sys-modal-head">
                <span class="detail-title" id="detailTitle"></span>
                <div class="detail-head-meta">
                    <span id="detailStatus"></span>
                    <button class="detail-close sys-modal-x" onclick="closeDetail()" aria-label="Close">&times;</button>
                </div>
            </div>
            <div class="detail-body sys-modal-body" id="detailBody"></div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>
        // Read-only look at what a verification would change. Hits a separate
        // endpoint that contains no DDL at all — see includes/db_verify_preview.php
        // for why this is an inspection rather than the migration with a flag.
        async function runPreview() {
            const btn = document.getElementById('previewBtn');
            btn.disabled = true;
            const original = btn.innerHTML;
            btn.innerHTML = '<span class="spinner-inline"></span> ' + window.t('system.db_verify.previewing');

            const area = document.getElementById('summaryArea');
            try {
                const response = await fetch('../../api/system/db_verify_preview.php');
                const data = await response.json();
                if (!data.success) {
                    area.innerHTML = '<div class="preview-panel"><p class="preview-line">'
                        + escapeHtml(window.t('system.db_verify.preview_failed', { error: data.error || '' })) + '</p></div>';
                } else {
                    area.innerHTML = renderPreview(data.preview);
                }
            } catch (error) {
                area.innerHTML = '<div class="preview-panel"><p class="preview-line">'
                    + escapeHtml(window.t('system.db_verify.preview_failed', { error: error.message })) + '</p></div>';
            }

            btn.disabled = false;
            btn.innerHTML = original;
        }

        function renderPreview(p) {
            const s = p.summary || { creates: 0, adds: 0, drops: 0 };
            let html = '<div class="preview-panel">'
                     + '<h3>' + escapeHtml(window.t('system.db_verify.preview_heading')) + '</h3>'
                     + '<p class="preview-readonly">' + escapeHtml(window.t('system.db_verify.preview_readonly')) + '</p>';

            if (!s.creates && !s.adds && !s.drops) {
                html += '<p class="preview-line">' + escapeHtml(window.t('system.db_verify.preview_none')) + '</p></div>';
                return html;
            }

            if (s.creates) {
                html += '<p class="preview-line">' + escapeHtml(window.t('system.db_verify.preview_creates', { count: s.creates }))
                      + ' — ' + escapeHtml((p.tables_to_create || []).join(', ')) + '</p>';
            }
            if (s.adds) {
                html += '<p class="preview-line">' + escapeHtml(window.t('system.db_verify.preview_adds', { count: s.adds })) + '</p>';
            }

            // The destructive list is the whole point of the feature, so it is not
            // one line in a summary — it names every item and why it goes.
            if (s.drops) {
                html += '<div class="preview-drops"><strong>'
                      + escapeHtml(window.t('system.db_verify.preview_drops', { count: s.drops })) + '</strong><br>'
                      + escapeHtml(window.t('system.db_verify.preview_drop_warn')) + '<ul>';
                (p.destructive || []).forEach(function (d) {
                    html += '<li><code>' + escapeHtml(d.table) + '.' + escapeHtml(d.name) + '</code> ('
                          + escapeHtml(d.kind) + ') — ' + escapeHtml(d.why) + '</li>';
                });
                html += '</ul></div>';
            } else {
                html += '<p class="preview-safe">' + escapeHtml(window.t('system.db_verify.preview_safe')) + '</p>';
            }

            return html + '</div>';
        }

        async function runVerification() {
            const btn = document.getElementById('verifyBtn');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-inline"></span> ' + window.t('system.db_verify.verifying');

            document.getElementById('summaryArea').innerHTML = '';
            document.getElementById('resultsArea').innerHTML = '<div class="placeholder-msg"><p>' + window.t('system.db_verify.checking') + '</p></div>';

            try {
                // POST: it changes the schema, so the endpoint refuses a GET (csrf.php).
                const response = await fetch('../../api/system/db_verify.php', { method: 'POST' });
                const data = await response.json();

                if (data.success) {
                    MODULE_META = data.modules || {};
                    renderResults(data.results, data.total_tables);
                } else {
                    document.getElementById('resultsArea').innerHTML =
                        '<div class="placeholder-msg is-error"><p>' + escapeHtml(window.t('system.db_verify.error', { message: data.error })) + '</p></div>';
                }
            } catch (error) {
                document.getElementById('resultsArea').innerHTML =
                    '<div class="placeholder-msg is-error"><p>' + escapeHtml(window.t('system.db_verify.connect_fail', { message: error.message })) + '</p></div>';
            }

            btn.disabled = false;
            btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg> ' + window.t('system.db_verify.run');
        }

        // Latest verify results + module metadata, held for filtering and the detail modal.
        let VERIFY_RESULTS = [];
        let MODULE_META = {};
        let STATUS_FILTER = '';   // '' = all; otherwise ok/created/updated/error

        function renderResults(results, total) {
            VERIFY_RESULTS = results;
            STATUS_FILTER = '';   // a fresh run clears any status filter

            const counts = { ok: 0, created: 0, updated: 0, error: 0, warning: 0 };
            results.forEach(r => counts[r.status] = (counts[r.status] || 0) + 1);

            // Each summary card with a non-zero count doubles as a filter for that
            // status (click Errors -> just the tables in error; click again to clear).
            const summaryCards = [
                { key: 'ok',      cls: 'summary-ok',      label: window.t('system.db_verify.count_ok') },
                { key: 'created', cls: 'summary-created', label: window.t('system.db_verify.count_created') },
                { key: 'updated', cls: 'summary-updated', label: window.t('system.db_verify.count_updated') },
                { key: 'error',   cls: 'summary-error',   label: window.t('system.db_verify.count_errors') },
                // 'warning' rows have existed since the mailbox checks and were
                // counted by the line above but never shown, so the only way to
                // find one was to scroll. Added when the schema-drift rows moved
                // from error to warning — quieter must not mean invisible.
                { key: 'warning', cls: 'summary-warning', label: dt('system.db_verify.count_warnings', 'Warnings') },
            ];
            let summaryHtml = '<div class="results-summary">';
            summaryCards.forEach(s => {
                const n = counts[s.key];
                const clickable = n > 0;
                const cls = 'summary-card ' + s.cls + (clickable ? ' clickable' : ' is-empty');
                const attrs = clickable
                    ? ` onclick="toggleStatusFilter('${s.key}')" title="${dt('system.db_verify.filter_status', 'Click to show only these')}"`
                    : '';
                summaryHtml += `<div class="${cls}" data-status="${s.key}"${attrs}><span class="count">${n}</span><span class="label">${s.label}</span></div>`;
            });
            summaryHtml += '</div>';
            document.getElementById('summaryArea').innerHTML = summaryHtml;

            // Module options: only the groups that actually have a table, sorted by label.
            const present = {};
            results.forEach(r => { present[r.module || 'other'] = true; });
            const modKeys = Object.keys(present).sort((a, b) => {
                const la = (MODULE_META[a] && MODULE_META[a].label) || a;
                const lb = (MODULE_META[b] && MODULE_META[b].label) || b;
                return la.localeCompare(lb);
            });
            let opts = `<option value="">${dt('system.db_verify.all_modules', 'All modules')}</option>`;
            modKeys.forEach(k => {
                const label = (MODULE_META[k] && MODULE_META[k].label) || k;
                const n = results.filter(r => (r.module || 'other') === k).length;
                opts += `<option value="${escapeHtml(k)}">${escapeHtml(label)} (${n})</option>`;
            });

            document.getElementById('toolbarArea').innerHTML =
                `<div class="verify-toolbar">
                    <input type="search" id="tableSearch" placeholder="${dt('system.db_verify.search_ph', 'Search tables…')}" oninput="applyFilters()" autocomplete="off">
                    <select id="moduleFilter" onchange="applyFilters()">${opts}</select>
                    <span class="toolbar-count" id="toolbarCount"></span>
                </div>`;

            renderGrid();
        }

        // Build the card grid from VERIFY_RESULTS (unfiltered — filtering just
        // toggles .is-hidden so we never rebuild the DOM on each keystroke).
        function renderGrid() {
            const grid = document.createElement('div');
            grid.className = 'card-grid';
            grid.id = 'cardGrid';

            VERIFY_RESULTS.forEach((r, i) => {
                const mod = r.module || 'other';
                const meta = MODULE_META[mod] || {};
                const modLabel = meta.label || mod;
                const color = meta.color || '#90a4ae';
                const hasFix = r.fix && r.fix.type === 'delete_orphans';

                const card = document.createElement('div');
                card.className = 'tcard' + (hasFix ? ' has-fix' : '');
                card.style.setProperty('--mod-color', color);
                card.dataset.table = r.table;
                card.dataset.module = mod;
                card.dataset.status = r.status;
                card.dataset.index = i;
                card.onclick = () => openDetail(i);
                card.innerHTML =
                    `<div class="tcard-name">${escapeHtml(r.table)}</div>
                     <div class="tcard-foot">
                        <span class="tcard-mod" title="${escapeHtml(modLabel)}"><span class="tcard-swatch"></span><span class="mod-label">${escapeHtml(modLabel)}</span></span>
                        ${hasFix ? '<span class="fix-flag">FIX</span>' : ''}
                        <span class="tcard-dot ${r.status}" title="${escapeHtml(statusLabel(r.status))}"></span>
                     </div>`;
                grid.appendChild(card);
            });

            const empty = document.createElement('div');
            empty.className = 'grid-empty is-hidden';
            empty.id = 'gridEmpty';
            empty.textContent = dt('system.db_verify.no_match', 'No tables match your filter.');
            grid.appendChild(empty);

            const area = document.getElementById('resultsArea');
            area.innerHTML = '';
            area.appendChild(grid);
            applyFilters();
        }

        // Toggle a status filter from a summary card (click active one to clear).
        function toggleStatusFilter(status) {
            STATUS_FILTER = (STATUS_FILTER === status) ? '' : status;
            document.querySelectorAll('.summary-card').forEach(c => {
                c.classList.toggle('selected', STATUS_FILTER !== '' && c.dataset.status === STATUS_FILTER);
            });
            applyFilters();
        }

        // Client-side filter: table-name substring + module + status. Visibility only.
        function applyFilters() {
            const q = (document.getElementById('tableSearch')?.value || '').trim().toLowerCase();
            const mod = document.getElementById('moduleFilter')?.value || '';
            let shown = 0;
            document.querySelectorAll('#cardGrid .tcard').forEach(card => {
                const matchQ = !q || card.dataset.table.toLowerCase().includes(q);
                const matchM = !mod || card.dataset.module === mod;
                const matchS = !STATUS_FILTER || card.dataset.status === STATUS_FILTER;
                const show = matchQ && matchM && matchS;
                card.classList.toggle('is-hidden', !show);
                if (show) shown++;
            });
            const emptyEl = document.getElementById('gridEmpty');
            if (emptyEl) emptyEl.classList.toggle('is-hidden', shown > 0);
            const countEl = document.getElementById('toolbarCount');
            if (countEl) countEl.textContent = dt('system.db_verify.showing', 'Showing {n} of {total}')
                .replace('{n}', shown).replace('{total}', VERIFY_RESULTS.length);
        }

        function statusLabel(status) {
            return status === 'ok'
                ? window.t('system.db_verify.status_ok')
                : status.charAt(0).toUpperCase() + status.slice(1);
        }

        // ---- Detail modal: live structure for one table --------------------
        async function openDetail(index) {
            const r = VERIFY_RESULTS[index];
            if (!r) return;
            const overlay = document.getElementById('detailOverlay');
            document.getElementById('detailTitle').textContent = r.table;
            document.getElementById('detailStatus').innerHTML =
                `<span class="status-pill ${r.status}">${escapeHtml(statusLabel(r.status))}</span>`;

            // Fix bar (if this table had orphaned rows) + verify details, then load structure.
            let head = '';
            if (r.details && r.details.length) {
                head += `<div class="detail-section"><h4>${dt('system.db_verify.verify_notes', 'Verification notes')}</h4>
                         <div class="detail-text">${escapeHtml(r.details.join('; '))}</div></div>`;
            }
            if (r.fix && r.fix.type === 'delete_orphans') {
                head += `<div class="detail-fixbar">
                    <span>${dt('system.db_verify.orphans_found', '{count} orphaned row(s) whose parent no longer exists.').replace('{count}', r.fix.count)}</span>
                    <button class="fix-btn" data-fix-table="${escapeHtml(r.fix.table)}" data-fix-count="${r.fix.count}">${dt('system.db_verify.fix', 'Fix')}</button>
                 </div>`;
            }
            document.getElementById('detailBody').innerHTML = head +
                `<div class="detail-loading">${dt('system.db_verify.loading_structure', 'Loading structure…')}</div>`;
            overlay.classList.add('open');

            // Wire the fix button (if present) before the async load replaces nothing below it.
            const fixBtn = document.querySelector('#detailBody .fix-btn');
            if (fixBtn) fixBtn.addEventListener('click', () => fixOrphans(fixBtn));

            // ⚠️ Not every result IS a table. The drift self-checks report under
            // a human label ("index backfill list", "column list"), which is not
            // an identifier — asking the server to describe it returned a blunt
            // "A valid table name is required" on top of the real message the
            // admin came to read (GH #113). Those rows have their details and
            // nothing to describe, so stop here rather than ask.
            if (!/^[a-zA-Z0-9_]+$/.test(r.table || '')) {
                const loading = document.querySelector('#detailBody .detail-loading');
                if (loading) loading.remove();
                return;
            }

            try {
                const res = await fetch('../../api/system/db_describe.php?table=' + encodeURIComponent(r.table));
                const data = await res.json();
                const loading = document.querySelector('#detailBody .detail-loading');
                if (!data.success) {
                    if (loading) loading.textContent = data.missing
                        ? dt('system.db_verify.detail_missing', 'This table does not exist in the database yet.')
                        : (data.error || 'Could not load table structure.');
                    return;
                }
                if (loading) loading.outerHTML = renderStructure(data);
            } catch (e) {
                const loading = document.querySelector('#detailBody .detail-loading');
                if (loading) loading.textContent = dt('system.db_verify.detail_failed', 'Failed to load structure: {message}').replace('{message}', e.message);
            }
        }

        function renderStructure(d) {
            let html = '';

            // Columns
            html += `<div class="detail-section"><h4>${dt('system.db_verify.cols', 'Columns')} (${d.columns.length})</h4>`;
            html += '<table class="detail-tbl"><thead><tr>' +
                `<th>${dt('system.db_verify.col_name', 'Name')}</th><th>${dt('system.db_verify.col_type', 'Type')}</th><th>${dt('system.db_verify.col_null', 'Null')}</th><th>${dt('system.db_verify.col_default', 'Default')}</th></tr></thead><tbody>`;
            d.columns.forEach(c => {
                let badge = '';
                if (c.key === 'PRI') badge = '<span class="kbadge pri">PK</span>';
                else if (c.key === 'UNI') badge = '<span class="kbadge uni">UQ</span>';
                else if (c.key === 'MUL') badge = '<span class="kbadge">IDX</span>';
                const def = c.default === null ? '<span class="detail-empty">NULL</span>' : escapeHtml(String(c.default));
                html += `<tr>
                    <td><code>${escapeHtml(c.name)}</code>${badge}</td>
                    <td><code>${escapeHtml(c.type)}</code></td>
                    <td>${c.nullable ? 'yes' : 'no'}</td>
                    <td>${def}</td>
                </tr>`;
            });
            html += '</tbody></table></div>';

            // Indexes
            html += `<div class="detail-section"><h4>${dt('system.db_verify.indexes', 'Indexes')} (${d.indexes.length})</h4>`;
            if (d.indexes.length) {
                html += '<table class="detail-tbl"><tbody>';
                d.indexes.forEach(ix => {
                    let badge = ix.primary ? '<span class="kbadge pri">PK</span>' : (ix.unique ? '<span class="kbadge uni">UNIQUE</span>' : '');
                    html += `<tr><td><code>${escapeHtml(ix.name)}</code>${badge}</td><td><code>${escapeHtml(ix.columns.join(', '))}</code></td></tr>`;
                });
                html += '</tbody></table>';
            } else {
                html += `<div class="detail-empty">${dt('system.db_verify.none', 'None')}</div>`;
            }
            html += '</div>';

            // Foreign keys
            html += `<div class="detail-section"><h4>${dt('system.db_verify.fks', 'Foreign keys')} (${d.foreign_keys.length})</h4>`;
            if (d.foreign_keys.length) {
                html += '<table class="detail-tbl"><thead><tr>' +
                    `<th>${dt('system.db_verify.col_name', 'Name')}</th><th>${dt('system.db_verify.fk_col', 'Column')}</th><th>${dt('system.db_verify.fk_ref', 'References')}</th><th>${dt('system.db_verify.fk_ondelete', 'On delete')}</th></tr></thead><tbody>`;
                d.foreign_keys.forEach(fk => {
                    html += `<tr>
                        <td><code>${escapeHtml(fk.name)}</code></td>
                        <td><code>${escapeHtml(fk.column)}</code></td>
                        <td><code>${escapeHtml(fk.references)}</code></td>
                        <td>${escapeHtml(fk.onDelete)}</td>
                    </tr>`;
                });
                html += '</tbody></table>';
            } else {
                html += `<div class="detail-empty">${dt('system.db_verify.none', 'None')}</div>`;
            }
            html += '</div>';

            return html;
        }

        function closeDetail() {
            document.getElementById('detailOverlay').classList.remove('open');
        }
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') closeDetail();
        });

        // Delete the orphaned rows behind a 'pending' FK, then re-run verification.
        async function fixOrphans(btn) {
            const table = btn.getAttribute('data-fix-table');
            const count = btn.getAttribute('data-fix-count');
            const msg = dt('system.db_verify.fix_confirm', 'Permanently delete {count} orphaned row(s) from {table}? Their parent record no longer exists, so this data is unreachable.')
                .replace('{count}', count).replace('{table}', table);
            if (!confirm(msg)) return;

            btn.disabled = true;
            btn.textContent = dt('system.db_verify.fixing', 'Fixing…');
            try {
                const res = await fetch('../../api/system/fix_orphans.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ table })
                });
                const data = await res.json();
                if (!data.success) {
                    alert(dt('system.db_verify.fix_failed', 'Fix failed: {message}').replace('{message}', data.error || 'unknown error'));
                    btn.disabled = false;
                    btn.textContent = dt('system.db_verify.fix', 'Fix');
                    return;
                }
                // Re-run verification — the FK should now add cleanly and the row clears.
                runVerification();
            } catch (e) {
                alert(dt('system.db_verify.fix_failed', 'Fix failed: {message}').replace('{message}', e.message));
                btn.disabled = false;
                btn.textContent = dt('system.db_verify.fix', 'Fix');
            }
        }

        // t() with an English fallback so untranslated locales don't show raw keys.
        function dt(key, fallback) {
            const v = window.t(key);
            return (v && v !== key) ? v : fallback;
        }

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
    </script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
