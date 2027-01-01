<?php
/**
 * Contracts Module - View Contract
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
require_once '../includes/money.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('contracts');

$current_page = 'dashboard';
$path_prefix = '../';
$translationNamespaces = ['common', 'contracts'];
// The domains renewed or billed under a contract (3.0.0) - Domains' data, so
// only for analysts who can open Domains.
$ctShowDomains = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'domains');
$ctShowProjects = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'projects');   // 3.2.0
$ctShowPos = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'purchase-orders');   // 7.0.0
// GH #217: a contract's equipment, tasks and calendar events belong to Assets, Tasks and
// Calendar - hidden when the analyst cannot open that module or it is switched off.
$ctShowAssets = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'assets');
$ctShowTasks = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'tasks');
$ctShowCalendar = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'calendar');
// GH #577: the software licences bought under the contract - Software's data, so only for
// analysts who can open Software.
$ctShowSoftware = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'software');
if ($ctShowDomains) $translationNamespaces[] = 'domains';
$contract_id = $_GET['id'] ?? null;

if (!$contract_id) {
    header('Location: index.php');
    exit;
}

// The recent trail (#124). Server-side here, rather than the JS ping the other
// modules use, because a contract IS its own page — opening one is a real
// navigation with a real URL, so the moment it is recorded is this one.
require_once '../includes/recent_trail.php';
entityVisit('contract', (int) $contract_id);
// The customer's name links to their People page (#153), for analysts who can open People.
$peopleBase = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'people') ? BASE_URL . 'people/' : null;
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('contracts', t('contracts.detail.page_title'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <script src="../assets/js/safe-html.js?v=6"></script>   <!-- contract term text is rich HTML: shown through the cleaner -->
    <link rel="stylesheet" href="../assets/css/record-preview.css?v=1">
    <script src="../assets/js/record-preview.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/domain-links.css?v=1">
    <link rel="stylesheet" href="../assets/css/contract-dp.css?v=1">
    <link rel="stylesheet" href="../assets/css/project-links.css?v=1">
    <link rel="stylesheet" href="../assets/css/po-links.css?v=1">
    <style>
        body { --accent: var(--con-accent, #f59e0b); }
        /* Full-screen layout with sidebar - matches contracts dashboard */
        .contracts-layout {
            display: flex;
            height: calc(100vh - 48px);
            background: var(--app-bg, #f5f5f5);
        }
        .contracts-sidebar {
            width: 260px;
            background: var(--surface, #fff);
            border-right: 1px solid var(--border, #ddd);
            padding: var(--space-5, 20px);
            overflow-y: auto;
            flex-shrink: 0;
        }
        .contracts-main {
            flex: 1;
            overflow-y: auto;
            padding: 30px;
        }

        .sidebar-section { margin-bottom: var(--space-6, 24px); }
        .sidebar-section h3 {
            font-size: var(--font-size-lg, 14px); font-weight: 600; color: var(--text, #333);
            margin: 0 0 var(--space-3, 12px) 0;
        }
        .sidebar-stat {
            display: flex; justify-content: space-between; align-items: center;
            padding: 10px var(--space-3, 12px); border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px); color: var(--text, #333); cursor: default; margin-bottom: var(--space-1, 4px);
        }
        .sidebar-stat .stat-value { font-weight: 700; font-size: var(--font-size-xl, 16px); }
        .sidebar-stat.warning .stat-value { color: var(--con-accent, #f59e0b); }
        .sidebar-links { display: flex; flex-direction: column; gap: var(--space-1, 4px); }
        .sidebar-link {
            display: flex; align-items: center; gap: 10px;
            padding: 10px var(--space-3, 12px); border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px); color: var(--text, #333);
            text-decoration: none; transition: all 0.15s;
        }
        .sidebar-link:hover { background: #fff7ed; color: var(--con-accent, #f59e0b); }
        .sidebar-link svg { width: 18px; height: 18px; flex-shrink: 0; }
        .sidebar-add-btn {
            display: block; width: 100%;
            padding: 10px var(--space-4, 16px);
            background: var(--con-accent, #f59e0b); color: #fff;
            border: none; border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px); font-weight: 500;
            cursor: pointer; transition: background 0.2s;
            text-align: center; text-decoration: none;
            box-sizing: border-box;
        }
        .sidebar-add-btn:hover { background: var(--con-accent-hover, #d97706); }

        .contract-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-xl, 10px);
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            overflow: hidden;
        }

        .contract-card-header {
            padding: var(--space-6, 24px) 30px;
            border-bottom: 1px solid var(--border-soft, #eee);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .contract-card-header h2 { margin: 0; font-size: var(--font-size-3xl, 20px); color: var(--text, #333); }

        .contract-card-header .actions { display: flex; gap: var(--space-2, 8px); }
        /* 🔴 THE ICONS ARE HIDDEN BY DEFAULT, i.e. ON DESKTOP, AND THIS LINE IS
           THE WHOLE REASON THE MARKUP IS SAFE TO ADD.

           The spans exist purely so the mobile layer has something to show in
           the bottom bar (LAYER 28j). The first version styled them here
           instead of hiding them, which put emoji beside every button label on
           the desktop screen — a change to desktop from a piece of mobile
           work, which is precisely what the rollout's one hard rule exists to
           prevent, and what makes every desktop screen need re-checking.

           🔑 `mobile.css` is @media-only by design, so it CANNOT set a desktop
           default — the wiki's "injected chrome must be hidden off-mobile"
           corollary. Anything a mobile layer reveals therefore has to be
           hidden at source, here, in the page's own stylesheet. */
        .cv-act-icon { display: none; }

        .contract-card-header .btn {
            padding: var(--space-2, 8px) var(--space-4, 16px); border-radius: var(--radius-sm, 4px); font-size: var(--font-size-md, 13px); font-weight: 500;
            text-decoration: none; cursor: pointer; transition: all 0.2s;
        }

        .btn-edit-contract { background: var(--con-accent, #f59e0b); color: #fff; border: none; }
        .btn-edit-contract:hover { background: var(--con-accent-hover, #d97706); }
        /* #615: Delete - outlined, so it never reads as the main action beside Edit. */
        .btn-delete-contract { background: transparent; color: var(--danger-accent, #c62828); border: 1px solid currentColor; }
        .btn-delete-contract:hover { background: var(--danger-bg, #fee2e2); }
        .btn-back { background: var(--surface-3, #e0e0e0); color: var(--text, #333); border: none; }
        .btn-back:hover { background: var(--surface-hover, #d0d0d0); }

        .contract-details {
            padding: 30px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: var(--space-6, 24px);
        }

        .detail-group label {
            display: block;
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            color: var(--text-dim, #888);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 6px;
        }

        .detail-group .value {
            font-size: var(--font-size-xl, 16px);
            color: var(--text, #333);
        }

        /* GH #611: a description typed on several lines keeps them - the same rule as a
           supplier's comments (.view-value.multiline). TRAP: escapeHtml() keeps the line
           breaks in the text, but HTML folds them into spaces unless this is set. */
        .detail-group .value.multiline { white-space: pre-wrap; overflow-wrap: anywhere; }

        .detail-group.full-width { grid-column: span 2; }

        .section-divider {
            grid-column: span 2;
            border-top: 1px solid var(--border-soft, #eee);
            padding-top: var(--space-4, 16px);
            margin-top: var(--space-1, 4px);
        }

        .section-divider h3 {
            margin: 0;
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--con-accent, #f59e0b);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .status-badge {
            display: inline-block; padding: var(--space-1, 4px) var(--space-2, 8px); border-radius: 3px;
            font-size: var(--font-size-md, 13px); font-weight: 500;
        }
        .status-badge.active { background: #d4edda; color: #155724; }
        .status-badge.expired { background: #f8d7da; color: #721c24; }
        .status-badge.expiring { background: #fff3cd; color: #856404; }

        .bool-yes { color: #155724; font-weight: 500; }
        .bool-no { color: var(--text-dim, #999); }
        /* GH #570: how the notice date was worked out, and a date set by hand. */
        .notice-sub { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); font-weight: 400; }
        .notice-late { color: var(--warning-text, #b45309); }
        .notice-record select, .notice-record input { max-width: 260px; padding: var(--space-1, 4px) var(--space-2, 8px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px); font: inherit; }
        .notice-record-row { grid-column: 1 / -1; }
        .notice-cycles { border-collapse: collapse; font-size: var(--font-size-sm, 12px); margin-top: var(--space-1, 4px); }
        .notice-cycles th, .notice-cycles td { text-align: left; padding: var(--space-1, 4px) var(--space-3, 12px) var(--space-1, 4px) 0; border-bottom: 1px solid var(--border-soft, #eee); }
        .notice-cycles th { color: var(--text-dim, #888); font-weight: 600; }
        .notice-tag { display: inline-block; padding: 0 var(--space-2, 8px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-lg, 8px); font-size: var(--font-size-xs, 11px); color: var(--text-dim, #888); font-weight: 400; }

        .dms-link a { color: var(--con-accent, #f59e0b); text-decoration: none; word-break: break-all; }
        .dms-link a:hover { text-decoration: underline; }

        .loading { text-align: center; padding: 60px; color: var(--text-dim, #999); }

        .terms-view-tabs { display: flex; gap: 0; border-bottom: 2px solid var(--border, #e0e0e0); margin-top: var(--space-2, 8px); }
        .terms-view-tab {
            padding: 10px var(--space-5, 20px); font-size: var(--font-size-md, 13px); font-weight: 500; color: var(--text-muted, #666); cursor: pointer;
            background: none; border: none; border-bottom: 2px solid transparent; margin-bottom: -2px; transition: all 0.15s;
        }
        .terms-view-tab:hover { color: var(--text, #333); background: var(--surface-hover, #f5f5f5); }
        .terms-view-tab.active { color: var(--con-accent, #f59e0b); border-bottom-color: var(--con-accent, #f59e0b); font-weight: 600; }
        .terms-view-panel { display: none; padding: var(--space-5, 20px) 0; }
        .terms-view-panel.active { display: block; }
        .terms-view-panel .rich-content { font-size: var(--font-size-lg, 14px); line-height: 1.6; color: var(--text, #333); }
        /* ⚠️ The list-indent fix for authored terms lives in mobile.css
           (LAYER 28l), NOT here, so it cannot touch the desktop render. The
           underlying cause — inbox.css's global `* { padding: 0 }` stripping a
           <ul>'s default indent — is present at every width, but on a desktop
           the panel's 30px of padding absorbs the markers and nothing looks
           wrong. See the note in 28l. */
        .terms-view-panel .rich-content table { border-collapse: collapse; width: 100%; }
        .terms-view-panel .rich-content td, .terms-view-panel .rich-content th { border: 1px solid var(--border, #ddd); padding: var(--space-2, 8px); }

        .btn-create-task { background: #6366f1; color: white; border: none; }
        .btn-create-task:hover { background: #4f46e5; }
        .btn-create-event { background: #0ea5e9; color: white; border: none; }
        .btn-create-event:hover { background: #0284c7; }
        .btn-equipment-report { background: #10b981; color: white; border: none; }
        .btn-equipment-report:hover { background: #059669; }

        /* The report menu. Three destinations for one report, so they are three
           rows of equal weight rather than one primary action and two
           afterthoughts - which of the three is right depends entirely on who
           is asking for it. */
        .cr-choice {
            display: flex; align-items: flex-start; gap: var(--space-3, 12px); width: 100%;
            padding: var(--space-3, 12px) 14px; margin-bottom: var(--space-2, 8px); cursor: pointer;
            border: 1px solid var(--border, #ddd); border-radius: var(--radius-lg, 8px);
            background: var(--surface, #fff); text-align: left; font: inherit;
            color: var(--text, #333); text-decoration: none;
        }
        .cr-choice:hover { background: var(--surface-hover, #f5f5f5); border-color: var(--con-accent, #f59e0b); }
        .cr-choice-icon { flex-shrink: 0; color: var(--con-accent, #f59e0b); margin-top: 1px; }
        .cr-choice-name { display: block; font-size: var(--font-size-md, 13px); font-weight: 600; }
        .cr-choice-desc { display: block; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); line-height: 1.45; }
        .cr-email-row { display: flex; gap: var(--space-2, 8px); margin-top: var(--space-1, 4px); }
        .cr-email-row input {
            flex: 1; padding: var(--space-2, 8px) 10px; font: inherit; font-size: var(--font-size-md, 13px);
            border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px);
            background: var(--surface, #fff); color: var(--text, #333);
        }
        .cr-email-row input:focus { outline: none; border-color: var(--con-accent, #f59e0b); }
        .cr-email-row button {
            padding: var(--space-2, 8px) var(--space-4, 16px); border: none; border-radius: var(--radius-md, 6px); cursor: pointer;
            font: inherit; font-size: var(--font-size-md, 13px); font-weight: 500;
            background: var(--con-accent, #f59e0b); color: #fff;
        }
        .cr-email-row button:disabled { opacity: .6; cursor: not-allowed; }
        .cr-count { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); margin: -4px 0 14px; }

        .related-list { padding: 0 30px var(--space-5, 20px) 30px; }
        .related-section { margin-bottom: var(--space-6, 24px); }
        .related-section h3 {
            margin: 0 0 10px 0; font-size: var(--font-size-md, 13px); font-weight: 600;
            color: var(--con-accent, #f59e0b); text-transform: uppercase; letter-spacing: 0.5px;
            padding-top: var(--space-4, 16px); border-top: 1px solid var(--border-soft, #eee);
        }
        .related-empty { color: var(--text-dim, #999); font-size: var(--font-size-md, 13px); padding: var(--space-2, 8px) 0; }
        .related-item {
            display: flex; align-items: center; gap: var(--space-3, 12px);
            padding: 10px 0; border-bottom: 1px solid var(--border-soft, #f0f0f0);
            font-size: var(--font-size-md, 13px);
        }
        .related-item:last-child { border-bottom: none; }
        .related-item a { color: var(--con-accent, #f59e0b); text-decoration: none; font-weight: 500; }
        .related-item a:hover { text-decoration: underline; }
        .related-item .meta { color: var(--text-muted, #666); }
        .related-item .meta-sep { color: var(--text-faint, #ccc); margin: 0 var(--space-1, 4px); }
        .related-pill {
            display: inline-block; padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px); font-weight: 500; background: var(--surface-3, #eee); color: var(--text, #333);
        }
        .related-pill.todo { background: #e5e7eb; color: #374151; }
        .related-pill.in-progress { background: #fde68a; color: #92400e; }
        .related-pill.done { background: #d1fae5; color: #065f46; }
        .related-pill.cancelled { background: #f3f4f6; color: #6b7280; }
        .related-pill.high, .related-pill.urgent { background: #fee2e2; color: #991b1b; }
        .related-cat-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; vertical-align: middle; margin-right: var(--space-1, 4px); }

        /* Equipment covered by this contract (discussion #106). */
        .related-section h3 { display: flex; align-items: center; justify-content: space-between; }
        .related-add {
            border: none; background: none; cursor: pointer; padding: 0;
            font: inherit; font-size: var(--font-size-sm, 12px); font-weight: 600; letter-spacing: 0;
            text-transform: none; color: var(--con-accent, #f59e0b);
        }
        .related-add:hover { text-decoration: underline; }
        /* The name takes the room, the note takes what is left, and the meta
           gets out of the way first - a location is the least useful thing on
           the row once you already know which contract you are looking at. */
        .related-item--asset > a { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .related-item--asset > .meta { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .asset-reference {
            flex: 1 1 120px; min-width: 90px; margin-left: auto;
            padding: var(--space-1, 4px) var(--space-2, 8px); font-size: var(--font-size-sm, 12px); font-family: inherit;
            border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px);
            background: var(--surface, #fff); color: var(--text, #333);
        }
        .asset-reference:focus { outline: none; border-color: var(--con-accent, #f59e0b); }
        .related-remove {
            flex-shrink: 0; width: 22px; height: 22px; line-height: 1;
            border: none; background: none; cursor: pointer;
            font-size: var(--font-size-2xl, 18px); color: var(--text-faint, #bbb); border-radius: var(--radius-sm, 4px);
        }
        .related-remove:hover { background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); }

        .asset-pick-results { max-height: 320px; overflow-y: auto; }
        .asset-pick {
            display: block; width: 100%; text-align: left; cursor: pointer;
            padding: 9px 10px; border: none; border-radius: var(--radius-md, 6px);
            background: none; font: inherit; color: var(--text, #333);
        }
        .asset-pick:hover { background: var(--surface-hover, #f5f5f5); }
        .asset-pick-name { display: block; font-size: var(--font-size-md, 13px); font-weight: 500; }
        .asset-pick-meta { display: block; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); }

        /* Modal (namespaced to avoid clash with .modal in inbox.css) */
        .cv-modal-overlay {
            position: fixed; inset: 0; background: rgba(0,0,0,0.45);
            display: none; align-items: center; justify-content: center; z-index: 2500;
        }
        .cv-modal-overlay.active { display: flex; }
        .cv-modal {
            background: var(--surface, #fff); border-radius: var(--radius-lg, 8px); box-shadow: 0 10px 40px rgba(0,0,0,0.2);
            width: 480px; max-width: calc(100vw - 40px); max-height: calc(100vh - 40px); overflow: auto;
        }
        .cv-modal-header {
            padding: var(--space-4, 16px) var(--space-5, 20px); border-bottom: 1px solid var(--border-soft, #eee);
            display: flex; justify-content: space-between; align-items: center;
        }
        .cv-modal-header h3 { margin: 0; font-size: var(--font-size-xl, 16px); color: var(--text, #333); }
        .cv-modal-close {
            background: none; border: none; font-size: var(--font-size-4xl, 24px); line-height: 1;
            color: var(--text-dim, #999); cursor: pointer; padding: 0;
        }
        .cv-modal-close:hover { color: var(--text, #333); }
        .cv-modal-body { padding: var(--space-5, 20px); }
        .cv-modal-body .form-group { margin-bottom: 14px; }
        .cv-modal-body label {
            display: block; margin-bottom: 6px; font-weight: 500;
            font-size: var(--font-size-md, 13px); color: var(--text, #333);
        }
        .cv-modal-body input, .cv-modal-body select, .cv-modal-body textarea {
            width: 100%; padding: var(--space-2, 8px) 10px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px); box-sizing: border-box; font-family: inherit;
        }
        .cv-modal-body textarea { height: 70px; resize: vertical; }
        .cv-modal-body input:focus, .cv-modal-body select:focus, .cv-modal-body textarea:focus {
            outline: none; border-color: var(--con-accent, #f59e0b); box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.1);
        }
        .cv-modal-row { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-3, 12px); }
        .cv-modal-footer {
            padding: 14px var(--space-5, 20px); border-top: 1px solid var(--border-soft, #eee);
            display: flex; justify-content: flex-end; gap: var(--space-2, 8px);
        }
        .cv-modal-footer .btn {
            padding: var(--space-2, 8px) var(--space-4, 16px); border-radius: var(--radius-sm, 4px); font-size: var(--font-size-md, 13px); font-weight: 500;
            cursor: pointer; border: none; transition: all 0.2s;
        }
        .cv-modal-footer .btn-primary { background: var(--con-accent, #f59e0b); color: #fff; }
        .cv-modal-footer .btn-primary:hover { background: var(--con-accent-hover, #d97706); }
        .cv-modal-footer .btn-primary:disabled { background: #fcd34d; cursor: not-allowed; }
        .cv-modal-footer .btn-secondary { background: var(--surface-3, #e0e0e0); color: var(--text, #333); }
        .cv-modal-footer .btn-secondary:hover { background: var(--surface-hover, #d0d0d0); }
        [data-theme-mode="dark"] .sidebar-link:hover { background: #3a2e12; }
        .checkbox-row { display: flex; align-items: center; gap: var(--space-2, 8px); }
        .checkbox-row input { width: auto; }
        .checkbox-row label { margin: 0; }
    </style>
    <!-- Mobile layer: linked AFTER this page's own <style> so its @media rules win on ties. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
</head>
<body data-mobile-module="contracts" data-mobile-page="contract-view">
    <?php include 'includes/header.php'; ?>

    <div class="contracts-layout">
        <!-- Left Sidebar -->
        <div class="contracts-sidebar">
            <div class="sidebar-section">
                <h3><?php echo htmlspecialchars(t('contracts.list.overview')); ?></h3>
                <div class="sidebar-stat">
                    <span><?php echo htmlspecialchars(t('contracts.nav.contracts')); ?></span>
                    <span class="stat-value" id="sideContracts">-</span>
                </div>
                <div class="sidebar-stat">
                    <span><?php echo htmlspecialchars(t('contracts.status.active')); ?></span>
                    <span class="stat-value" id="sideActive">-</span>
                </div>
                <div class="sidebar-stat warning">
                    <span><?php echo htmlspecialchars(t('contracts.list.expiring_90d')); ?></span>
                    <span class="stat-value" id="sideExpiring">-</span>
                </div>
                <div class="sidebar-stat">
                    <span><?php echo htmlspecialchars(t('contracts.nav.suppliers')); ?></span>
                    <span class="stat-value" id="sideSuppliers">-</span>
                </div>
                <div class="sidebar-stat">
                    <span><?php echo htmlspecialchars(t('contracts.nav.contacts')); ?></span>
                    <span class="stat-value" id="sideContacts">-</span>
                </div>
            </div>

            <div class="sidebar-section">
                <a href="edit.php" class="sidebar-add-btn">+ <?php echo htmlspecialchars(t('contracts.list.new_contract')); ?></a>
            </div>
        </div>

        <!-- Main Content -->
        <div class="contracts-main">
            <div class="contract-card" id="contractCard">
                <div class="loading"><?php echo htmlspecialchars(t('contracts.detail.loading')); ?></div>
            </div>
        </div>
    </div>

    <script>
        const API_BASE = '../api/contracts/';
        const PEOPLE_BASE = <?php echo json_encode($peopleBase); ?>;
        const TASKS_API = '../api/tasks/';
        const CONTRACTS_API = '../api/contracts/';
        const CALENDAR_API = '../api/calendar/';
        const contractId = <?php echo json_encode($contract_id); ?>;
        let currentContract = null;
        let analystOptions = [];
        let teamOptions = [];
        let categoryOptions = [];

        document.addEventListener('DOMContentLoaded', function() {
            loadStats();
            loadContract();
        });

        async function loadStats() {
            try {
                const response = await fetch(API_BASE + 'get_dashboard_stats.php');
                const data = await response.json();
                if (data.success) {
                    document.getElementById('sideContracts').textContent = data.stats.contracts;
                    document.getElementById('sideActive').textContent = data.stats.active_contracts;
                    document.getElementById('sideExpiring').textContent = data.stats.expiring_soon;
                    document.getElementById('sideSuppliers').textContent = data.stats.suppliers;
                    document.getElementById('sideContacts').textContent = data.stats.contacts;
                }
            } catch (error) { console.error('Error loading stats:', error); }
        }

        async function loadContract() {
            try {
                const response = await fetch(API_BASE + 'get_contract.php?id=' + contractId);
                const data = await response.json();
                if (data.success) {
                    currentContract = data.contract;
                    renderContract(data.contract);
                    loadAndRenderContractTerms();
                    loadRelatedItems();

                    // The Edit page signposts here with #equipment. This page
                    // builds its body in JavaScript, so by the time the section
                    // exists the browser has long since given up trying to scroll
                    // to it — a fragment link would open the page at the top and
                    // look like the signpost was wrong. Do it ourselves.
                    if (window.location.hash === '#equipment') {
                        const target = document.getElementById('equipment');
                        // Instant, not smooth: this stands in for what a fragment
                        // link does natively, and that is a jump. A smooth scroll
                        // here also could not be verified — it does not complete
                        // under a headless browser's virtual clock, so the check
                        // that this works at all would have had to be taken on
                        // trust.
                        if (target) target.scrollIntoView();
                    }
                } else {
                    document.getElementById('contractCard').innerHTML =
                        '<div class="loading" style="color:#d13438;">' + escapeHtml(window.t('contracts.detail.error_prefix')) + ' ' + escapeHtml(data.error) + '</div>';
                }
            } catch (error) {
                document.getElementById('contractCard').innerHTML =
                    '<div class="loading" style="color:#d13438;">' + escapeHtml(window.t('contracts.detail.load_failed')) + '</div>';
            }
        }

        /*
         * Each action below carries an icon span and a label span — the shape
         * knowledge/index.php uses for its article action bar. On a phone
         * LAYER 28j hides the labels and pins the row to the bottom of the
         * screen, icon-only, where a thumb is; on a desktop the icons simply
         * sit beside the words and nothing else changes.
         *
         * A "title" on EVERY one of them, and it is not decoration: hiding the
         * label with display:none takes it out of the accessibility tree too,
         * so the title becomes the button's only accessible name. Without it
         * the phone bar is five unnamed buttons to a screen reader.
         *
         * NOTE the comment lives HERE and not inside the template below. It
         * was written as an HTML comment inside that backtick template literal
         * and it contained backticks of its own, which closed the string and
         * took the whole <script> block with it — renderContract and
         * loadContract both came out undefined and the page sat on "Loading
         * contract..." for ever. A backtick in a comment is still a backtick.
         */
        function renderContract(c) {
            const status = getContractStatus(c);
            // In the viewer's own format (GH #189); a value with no currency gets no symbol rather than a guessed one.
            const contractValue = c.contract_value ? (c.currency ? Money.format(c.contract_value, c.currency) : Money.number(c.contract_value)) : '-';

            document.getElementById('contractCard').innerHTML = `
                <div class="contract-card-header">
                    <h2>${escapeHtml(c.contract_number)} — ${escapeHtml(c.title)}</h2>
                    <div class="actions">
                        <a href="index.php" class="btn btn-back"><span class="cv-act-icon" aria-hidden="true">←</span><span class="cv-act-label">${escapeHtml(window.t('contracts.detail.back'))}</span></a>
                        ${window.CT_SHOW_TASKS ? `<button type="button" class="btn btn-create-task" onclick="openTaskModal()"><span class="cv-act-icon" aria-hidden="true">✅</span><span class="cv-act-label">${escapeHtml(window.t('contracts.detail.task'))}</span></button>` : ''}
                        ${window.CT_SHOW_CALENDAR ? `<button type="button" class="btn btn-create-event" onclick="openEventModal()"><span class="cv-act-icon" aria-hidden="true">📅</span><span class="cv-act-label">${escapeHtml(window.t('contracts.detail.calendar'))}</span></button>` : ''}
                        ${window.CT_SHOW_ASSETS ? `<button type="button" class="btn btn-equipment-report" onclick="openReportModal()"><span class="cv-act-icon" aria-hidden="true">🖨️</span><span class="cv-act-label">${escapeHtml(window.t('contracts.report.button'))}</span></button>` : ''}<!-- GH #217: each button only while its module is on -->
                        <a href="edit.php?id=${c.id}" class="btn btn-edit-contract"><span class="cv-act-icon" aria-hidden="true">✏️</span><span class="cv-act-label">${escapeHtml(window.t('contracts.actions.edit'))}</span></a>
                        <button type="button" class="btn btn-delete-contract" id="cvDelete" onclick="deleteContract()"><span class="cv-act-icon" aria-hidden="true">🗑️</span><span class="cv-act-label">${escapeHtml(window.t('contracts.actions.delete'))}</span></button>
                    </div>
                </div>
                <div class="contract-details">
                    ${c.multi_company && c.company_name ? `<div class="detail-group full-width">
                        <label>${escapeHtml(window.t('contracts.detail.company'))}</label>
                        <div class="value">${escapeHtml(c.company_name)}</div>
                    </div>` : ''}
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.contract_number'))}</label>
                        <div class="value">${escapeHtml(c.contract_number)}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.status'))}</label>
                        <div class="value"><span class="status-badge ${status.class}">${escapeHtml(status.label)}</span></div>
                    </div>
                    <div class="detail-group full-width">
                        <label>${escapeHtml(window.t('contracts.detail.title_label'))}</label>
                        <div class="value">${escapeHtml(c.title)}</div>
                    </div>
                    ${c.description ? `<div class="detail-group full-width">
                        <label>${escapeHtml(window.t('contracts.detail.description'))}</label>
                        <div class="value multiline">${escapeHtml(c.description)}</div>
                    </div>` : ''}
                    ${c.party_type === 'customer' ? `<div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.party.customer'))}</label>
                        <div class="value">${peopleLink('company.php', c.customer_tenant_id, c.customer_company_name)}${c.customer_company_name && c.customer_person_name ? '<br>' : ''}${c.customer_person_name ? peopleLink('person.php', c.customer_user_id, c.customer_person_name) + (c.customer_person_email ? ' <span style="color:var(--text-dim, #888);">' + escapeHtml(c.customer_person_email) + '</span>' : '') : ''}${!c.customer_company_name && !c.customer_person_name ? '-' : ''}</div>
                    </div>` : `<div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.supplier'))}</label>
                        <div class="value">${escapeHtml(c.supplier_name || '-')}${c.supplier_trading_name ? ' <span style="color:var(--text-dim, #888);">(t/a ' + escapeHtml(c.supplier_trading_name) + ')</span>' : ''}</div>
                    </div>
                    ${c.supplier_customer_number ? `<div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.suppliers.customer_number'))}</label>
                        <div class="value">${escapeHtml(c.supplier_customer_number)}</div>
                    </div>` : ''}`}
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.owner'))}</label>
                        <div class="value">${escapeHtml(c.owner_name || '-')}</div>
                    </div>

                    <div class="section-divider"><h3>${escapeHtml(window.t('contracts.detail.section_dates'))}</h3></div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.start_date'))}</label>
                        <div class="value">${formatDate(c.contract_start)}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.end_date'))}</label>
                        <div class="value">${formatDate(c.contract_end)}</div>
                    </div>
                    ${noticeDetailHtml(c)}

                    <div class="section-divider"><h3>${escapeHtml(window.t('contracts.detail.section_financial'))}</h3></div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.contract_value'))}</label>
                        <div class="value">${contractValue}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.payment_schedule'))}</label>
                        <div class="value">${escapeHtml(c.payment_schedule_name || '-')}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.cost_centre'))}</label>
                        <div class="value">${c.cost_centre_label ? escapeHtml(c.cost_centre_label) : (c.cost_centre ? escapeHtml(window.t('contracts.edit.cost_centre_previous', { text: c.cost_centre })) : '-')}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.location'))}</label>
                        <div class="value">${escapeHtml(c.location_path || '-')}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.dms_link'))}</label>
                        <div class="value dms-link">${c.dms_link ? '<a href="' + escapeHtml(c.dms_link) + '" target="_blank">' + escapeHtml(c.dms_link) + '</a>' : '-'}</div>
                    </div>

                    <div class="section-divider"><h3>${escapeHtml(window.t('contracts.detail.section_terms'))}</h3></div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.terms'))}</label>
                        <div class="value">${escapeHtml(formatTermsStatus(c.terms_status))}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.personal_data_transferred'))}</label>
                        <div class="value">${formatBool(c.personal_data_transferred)}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.dpia_required'))}</label>
                        <div class="value">${formatBool(c.dpia_required)}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.dpia_completed_date'))}</label>
                        <div class="value">${formatDate(c.dpia_completed_date)}</div>
                    </div>
                    ${c.dpia_dms_link ? `<div class="detail-group full-width">
                        <label>${escapeHtml(window.t('contracts.detail.dpia_dms_link'))}</label>
                        <div class="value dms-link"><a href="${escapeHtml(c.dpia_dms_link)}" target="_blank">${escapeHtml(c.dpia_dms_link)}</a></div>
                    </div>` : ''}
                    ${c.data_protection && window.ContractDp ? `<div class="detail-group full-width">
                        <label>${escapeHtml(window.t('contracts.dp.section'))}</label>
                        <div class="value">${ContractDp.viewHtml(c.data_protection, c.supplier_trading_name || c.supplier_name || '')}</div>
                    </div>` : ''}

                    <div class="section-divider"><h3>${escapeHtml(window.t('contracts.detail.section_system'))}</h3></div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.created'))}</label>
                        <div class="value">${formatDate(c.created_datetime)}</div>
                    </div>
                    <div class="detail-group">
                        <label>${escapeHtml(window.t('contracts.detail.active'))}</label>
                        <div class="value">${c.is_active ? '<span class="bool-yes">' + escapeHtml(window.t('common.yes')) + '</span>' : '<span class="bool-no">' + escapeHtml(window.t('common.no')) + '</span>'}</div>
                    </div>
                </div>
                <div class="related-list">
                    ${window.CT_SHOW_ASSETS ? `<div class="related-section" id="equipment">
                        <h3>
                            ${escapeHtml(window.t('contracts.detail.linked_assets'))}
                            <button type="button" class="related-add" onclick="openAssetPicker()">${escapeHtml(window.t('contracts.detail.add_asset'))}</button>
                        </h3>
                        <div id="relatedAssetsList" class="related-empty">${escapeHtml(window.t('common.loading'))}</div>
                    </div>` : ''}
                    ${window.CT_SHOW_PROJECTS ? '<div class="related-section" id="relatedProjectsSection"><h3>' + escapeHtml(window.tf ? window.tf('projects.links_other.title', 'Projects') : 'Projects') + '</h3><div id="relatedProjectsList"></div></div>' : ''}
                    ${window.CT_SHOW_POS ? '<div class="related-section" id="relatedPurchaseOrdersSection"><h3>' + escapeHtml(window.t('common.po_panel.title')) + '</h3><div id="relatedPurchaseOrdersList"></div></div>' : ''}
                    ${window.CT_SHOW_SOFTWARE ? '<div class="related-section" id="relatedLicencesSection"><h3>' + escapeHtml(window.t('contracts.detail.related_licences')) + '</h3><div id="relatedLicencesList" class="related-empty">' + escapeHtml(window.t('common.loading')) + '</div></div>' : ''}
                    ${window.CT_SHOW_DOMAINS ? '<div class="related-section" id="relatedDomainsSection"><h3>' + escapeHtml(window.t('domains.links.domains_title')) + '</h3><div id="relatedDomainsList"></div></div>' : ''}
                    ${window.CT_SHOW_TASKS ? `<div class="related-section" id="relatedTasksSection">
                        <h3>${escapeHtml(window.t('contracts.detail.related_tasks'))}</h3>
                        <div id="relatedTasksList" class="related-empty">${escapeHtml(window.t('common.loading'))}</div>
                    </div>` : ''}
                    ${window.CT_SHOW_CALENDAR ? `<div class="related-section" id="relatedEventsSection">
                        <h3>${escapeHtml(window.t('contracts.detail.related_events'))}</h3>
                        <div id="relatedEventsList" class="related-empty">${escapeHtml(window.t('common.loading'))}</div>
                    </div>` : ''}
                </div>
            `;
        }

        /**
         * The badge a contract shows. Kept identical to the copy in
         * contracts/index.php - the list and the record must never disagree
         * about what colour a contract is.
         *
         * 🔑 THE COLOUR COMES FROM THE DATES. THE WORDS COME FROM THE STATUS.
         * See the full explanation on the copy in contracts/index.php. The
         * short version: this used to paint any contract with a status green,
         * so the shipped "Expiring Soon" status produced a GREEN badge reading
         * "Expiring Soon", and only a contract with NO status could go amber.
         *
         * ⚠️ Never key on the status NAME - contract_statuses is editable in
         * Settings and translated.
         */
        function getContractStatus(c) {
            if (!c.is_active) return { class: 'expired', label: window.t('contracts.status.inactive') };

            let cls   = 'active';
            let label = window.t('contracts.status.active');

            if (c.contract_end) {
                const end = new Date(c.contract_end);
                const today = new Date(); today.setHours(0,0,0,0);
                const daysLeft = Math.ceil((end - today) / (1000*60*60*24));
                if (daysLeft < 0) {
                    cls = 'expired';
                    label = window.t('contracts.status.expired');
                } else if (daysLeft <= 90) {
                    cls = 'expiring';
                    label = window.t('contracts.status.expiring');
                }
            }

            // Past the end date the date is the whole truth, so the computed
            // word wins over a status nobody remembered to change.
            if (c.contract_status_name && cls !== 'expired') label = c.contract_status_name;

            return { class: cls, label: label };
        }

        /**
         * GH #570: the term, the notice period and the last day to give notice, with how it
         * was worked out. Before Database Verification (no c.notice), the two fields as before.
         */
        function noticeDetailHtml(c) {
            const grp = (label, value) => '<div class="detail-group"><label>' + escapeHtml(label) + '</label><div class="value">' + value + '</div></div>';
            const N = (k, p) => window.t('contracts.notice.' + k, p);
            const n = c.notice;
            if (!n) {
                return grp(window.t('contracts.detail.notice_period'), c.notice_period_days ? escapeHtml(window.t('contracts.detail.days', { n: c.notice_period_days })) : '-')
                     + grp(window.t('contracts.detail.notice_date'), formatDate(c.notice_date));
            }
            const term = n.term_type === 'auto' && n.renewal_months ? N('term_auto_every', { n: n.renewal_months }) : N('term_' + (n.term_type || 'fixed'));
            let html = grp(N('term'), escapeHtml(term));
            const amount = n.notice_amount != null ? n.notice_amount : c.notice_period_days;
            const unit = n.notice_amount != null ? (n.notice_unit || 'days') : 'days';
            let period = amount != null && amount !== '' ? N('period_' + unit + (Number(amount) === 1 ? '_one' : ''), { n: amount }) : '';
            if (period && n.notice_end_of) period = N('notice_end_of_txt', { period: period, endof: N('end_of_' + n.notice_end_of) });
            html += grp(window.t('contracts.detail.notice_period'), period ? escapeHtml(period) : '-');
            let last = formatDate(c.notice_date);
            const calc = n.calc;
            if (n.override && c.notice_date) {
                last += ' <span class="notice-tag">' + escapeHtml(N('by_hand')) + '</span>';
            } else if (calc && calc.deadline) {
                const p = N('period_' + calc.unit + (calc.amount === 1 ? '_one' : ''), { n: calc.amount });
                let w = N('working', { end: formatDate(calc.termination), period: p, deadline: formatDate(calc.deadline) });
                if (calc.end_of) w = N('working_end_of', { end: formatDate(calc.termination), endof: N('end_of_' + calc.end_of) }) + '; ' + w;
                last += '<div class="notice-sub">' + escapeHtml(w) + '</div>';
                if (calc.next_term) last += '<div class="notice-sub notice-late">' + escapeHtml(N('next_term', { deadline: formatDate(calc.deadline), end: formatDate(calc.termination) })) + '</div>';
            } else if (calc && !calc.deadline && n.term_type === 'open') {
                last = '<div class="notice-sub">' + escapeHtml(N('any_time', { period: N('period_' + calc.unit + (calc.amount === 1 ? '_one' : ''), { n: calc.amount }) })) + '</div>';
            }
            html += grp(N('last_day'), last);
            if (n.term_type === 'open' && calc && calc.termination) html += grp(N('next_termination'), formatDate(calc.termination));
            html += noticeDecisionHtml(n);
            html += noticeEarlierTermsHtml(n);
            return html;
        }

        /** GH #570 stage 3: the terms that ended when the contract rolled forward. */
        function noticeEarlierTermsHtml(n) {
            const rows = n.earlier_terms || [];
            if (!rows.length) return '';
            const N = (k, p) => window.t('contracts.notice.' + k, p);
            const body = rows.map(r => '<tr><td>' + formatDate(r.contract_end) + '</td><td>' + formatDate(r.notice_date) + '</td><td>'
                + escapeHtml(N('decision_' + (r.decision || 'none'))) + '</td><td>' + (r.notice_sent_date ? formatDate(r.notice_sent_date) : escapeHtml(N('not_sent')))
                + '</td><td>' + formatDate(r.new_contract_end) + '</td></tr>').join('');
            return '<div class="detail-group notice-record-row"><label>' + escapeHtml(N('earlier_terms')) + '</label><table class="notice-cycles"><thead><tr><th>'
                + escapeHtml(N('col_ended')) + '</th><th>' + escapeHtml(N('last_day')) + '</th><th>' + escapeHtml(N('decision')) + '</th><th>'
                + escapeHtml(N('notice_sent')) + '</th><th>' + escapeHtml(N('col_renewed_to')) + '</th></tr></thead><tbody>' + body + '</tbody></table>'
                + '<div class="notice-sub">' + escapeHtml(N('earlier_terms_hint')) + '</div></div>';
        }

        /** GH #570 stage 2: the renewal decision and notice sent - who and when, and the controls to record them. */
        function noticeDecisionHtml(n) {
            const d = n.decision;
            if (!d) return '';   // before Database Verification
            const N = (k, p) => window.t('contracts.notice.' + k, p);
            const when = s => s ? (window.fmtDateTime ? fmtDateTime(s) : s) : '';
            const decMeta = d.decision && d.decided_by_name ? '<div class="notice-sub">' + escapeHtml(N('decided_meta', { name: d.decided_by_name, when: when(d.decided_datetime) })) + '</div>' : '';
            const sentMeta = d.notice_sent_date && d.sent_by_name ? '<div class="notice-sub">' + escapeHtml(N('notice_sent_meta', { name: d.sent_by_name })) + '</div>' : '';
            if (!n.can_record) {
                return '<div class="detail-group"><label>' + escapeHtml(N('decision')) + '</label><div class="value">' + escapeHtml(N('decision_' + (d.decision || 'none'))) + decMeta + '</div></div>'
                     + '<div class="detail-group"><label>' + escapeHtml(N('notice_sent')) + '</label><div class="value">' + (d.notice_sent_date ? formatDate(d.notice_sent_date) : escapeHtml(N('not_sent'))) + sentMeta + '</div></div>';
            }
            const opts = ['', 'renew', 'renegotiate', 'terminate'].map(k => '<option value="' + k + '"' + ((d.decision || '') === k ? ' selected' : '') + '>' + escapeHtml(N('decision_' + (k || 'none'))) + '</option>').join('');
            return '<div class="detail-group"><label for="noticeDecision">' + escapeHtml(N('decision')) + '</label><div class="value notice-record">'
                 + '<select id="noticeDecision">' + opts + '</select>' + decMeta + '</div></div>'
                 + '<div class="detail-group"><label for="noticeSentDate">' + escapeHtml(N('notice_sent')) + '</label><div class="value notice-record">'
                 + '<input type="date" id="noticeSentDate" value="' + escapeHtml(d.notice_sent_date || '') + '">' + sentMeta + '</div></div>'
                 + '<div class="detail-group notice-record-row"><button type="button" class="btn btn-primary btn-sm" onclick="saveNoticeDecision()">' + escapeHtml(N('record')) + '</button>'
                 + '<div class="notice-sub">' + escapeHtml(N('never_sends')) + '</div></div>';
        }

        /** Saves the decision and notice sent (api/contracts/notice_decision.php), then redraws the contract. */
        async function saveNoticeDecision() {
            try {
                const r = await fetch(API_BASE + 'notice_decision.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: parseInt(contractId, 10), decision: document.getElementById('noticeDecision').value, notice_sent_date: document.getElementById('noticeSentDate').value })
                });
                const d = await r.json();
                if (!d.success) throw new Error(d.error || '');
                showToast(window.t('contracts.notice.recorded'), 'success');
                loadContract();
            } catch (e) {
                showToast(window.t('contracts.detail.error_prefix') + ' ' + (e.message || window.t('contracts.detail.save_failed')), 'error');
            }
        }

        function formatDate(dateStr) {
            if (!dateStr) return '-';
            const d = new Date(dateStr);
            return fmtNaiveDate(d);
        }

        function formatBool(val) {
            if (val === null || val === undefined || val === '') return '<span class="bool-no">-</span>';
            return val == 1 ? '<span class="bool-yes">' + escapeHtml(window.t('common.yes')) + '</span>' : '<span class="bool-no">' + escapeHtml(window.t('common.no')) + '</span>';
        }

        function formatTermsStatus(val) {
            if (!val) return '-';
            const labels = {
                received: window.t('contracts.terms_status.received'),
                reviewed: window.t('contracts.terms_status.reviewed'),
                agreed: window.t('contracts.terms_status.agreed')
            };
            return labels[val] || val;
        }

        /** " (Supplier: X)" or " (Customer: X)" for a task or event made from this contract (#153). */
        // A name, linked to its People page when the reader can open People.
        function peopleLink(page, id, name) {
            if (!name) return '';
            return PEOPLE_BASE && id ? '<a href="' + PEOPLE_BASE + page + '?id=' + encodeURIComponent(id) + '">' + escapeHtml(name) + '</a>' : escapeHtml(name);
        }

        function partySuffix(c) {
            if (c.party_type === 'customer') {
                return c.party_label ? ' ' + window.t('contracts.party.customer_suffix', { customer: c.party_label }) : '';
            }
            return c.supplier_name ? ' ' + window.t('contracts.detail.supplier_suffix', { supplier: c.supplier_name }) : '';
        }

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // Contract Terms Detail (read-only)
        async function loadAndRenderContractTerms() {
            try {
                const [tabsResp, valuesResp] = await Promise.all([
                    fetch(API_BASE + 'get_contract_term_tabs.php'),
                    fetch(API_BASE + 'get_contract_terms.php?contract_id=' + contractId)
                ]);
                const tabsData = await tabsResp.json();
                const valuesData = await valuesResp.json();

                if (!tabsData.success || !valuesData.success) return;

                const activeTabs = tabsData.contract_term_tabs.filter(t => t.is_active);
                if (activeTabs.length === 0) return;

                const valueMap = {};
                (valuesData.contract_terms || []).forEach(tv => {
                    valueMap[tv.term_tab_id] = tv.content || '';
                });

                const hasAnyContent = activeTabs.some(tab => valueMap[tab.id] && valueMap[tab.id].trim());
                if (!hasAnyContent) return;

                const tabButtons = activeTabs.map((tab, i) =>
                    `<button class="terms-view-tab ${i === 0 ? 'active' : ''}" data-tab-id="${tab.id}" onclick="switchViewTermTab(${tab.id})">${escapeHtml(tab.name)}</button>`
                ).join('');

                const tabPanels = activeTabs.map((tab, i) =>
                    `<div class="terms-view-panel ${i === 0 ? 'active' : ''}" id="viewTermPanel_${tab.id}"><div class="rich-content">${valueMap[tab.id] ? (typeof safeHtmlFragment === 'function' ? safeHtmlFragment(valueMap[tab.id]) : escapeHtml(valueMap[tab.id])) : '<span style="color:var(--text-dim, #999);">' + escapeHtml(window.t('contracts.detail.no_content')) + '</span>'}</div></div>`
                ).join('');

                const termsHtml = `
                    <div class="section-divider"><h3>${escapeHtml(window.t('contracts.detail.terms_detail'))}</h3></div>
                    <div class="detail-group full-width">
                        <div class="terms-view-tabs">${tabButtons}</div>
                        ${tabPanels}
                    </div>
                `;

                // Insert before the System section divider
                const dividers = document.querySelectorAll('.section-divider');
                const systemDivider = dividers[dividers.length - 1];
                systemDivider.insertAdjacentHTML('beforebegin', termsHtml);

            } catch (error) {
                console.error('Error loading contract terms:', error);
            }
        }

        function switchViewTermTab(tabId) {
            document.querySelectorAll('.terms-view-tab').forEach(btn => btn.classList.remove('active'));
            document.querySelector('.terms-view-tab[data-tab-id="' + tabId + '"]').classList.add('active');
            document.querySelectorAll('.terms-view-panel').forEach(p => p.classList.remove('active'));
            document.getElementById('viewTermPanel_' + tabId).classList.add('active');
        }

        // Related items
        async function loadRelatedItems() {
            if (window.CT_SHOW_ASSETS) loadRelatedAssets();   // GH #217
            if (window.CT_SHOW_DOMAINS && window.DomainLinks && currentContract) {
                DomainLinks.mount(document.getElementById('relatedDomainsList'), { kind: 'contract', id: currentContract.id, base: window.CT_BASE, bare: true });
            }
            if (window.CT_SHOW_PROJECTS && window.ProjectLinks && currentContract) {
                ProjectLinks.mount(document.getElementById('relatedProjectsList'), { kind: 'contract', id: currentContract.id, base: window.CT_BASE, bare: true });
            }
            // 7.0.0: the POs bought under this contract, and what they add up to against its value.
            if (window.CT_SHOW_POS && window.PoLinks && currentContract) {
                PoLinks.mount(document.getElementById('relatedPurchaseOrdersList'), { kind: 'contract', id: currentContract.id, base: window.CT_BASE, bare: true, totals: true,
                    value: currentContract.contract_value ? { amount: Number(currentContract.contract_value), currency: currentContract.currency } : null });
            }
            if (window.CT_SHOW_TASKS) loadRelatedTasks();       // GH #217
            if (window.CT_SHOW_SOFTWARE) loadRelatedLicences(); // GH #577
            if (window.CT_SHOW_CALENDAR) loadRelatedEvents();
        }

        // ── Equipment covered by this contract (discussion #106) ─────────────
        //
        // ⚠️ This list is filtered on the server to the companies the reader can
        // reach, and it deliberately does NOT report how many were withheld. A
        // count of what you cannot see is a leak of its own.
        async function loadRelatedAssets() {
            const list = document.getElementById('relatedAssetsList');
            try {
                const resp = await fetch(CONTRACTS_API + 'get_contract_assets.php?contract_id=' + contractId);
                const data = await resp.json();
                if (!data.success) {
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.assets_load_failed')) + '</div>';
                    return;
                }
                list.className = '';
                if (!data.assets.length) {
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.no_linked_assets')) + '</div>';
                    return;
                }
                list.innerHTML = data.assets.map(a => `
                    <div class="related-item related-item--asset">
                        <a href="../asset-management/index.php?asset=${a.asset_id}">${escapeHtml(assetLabel(a))}</a>
                        ${window.FreeITSMPreview ? window.FreeITSMPreview.badge('asset', a.asset_id) : ''}
                        <span class="meta">
                            ${a.type_name ? escapeHtml(a.type_name) : ''}
                            ${a.type_name && a.location_name ? '<span class="meta-sep">•</span>' : ''}
                            ${a.location_name ? escapeHtml(a.location_name) : ''}
                        </span>
                        <input type="text" class="asset-reference" value="${escapeHtml(a.reference || '')}"
                               maxlength="190"
                               placeholder="${escapeHtml(window.t('contracts.detail.asset_reference_placeholder'))}"
                               onchange="saveAssetReference(${a.link_id}, this.value)">
                        <button type="button" class="related-remove" title="${escapeHtml(window.t('contracts.detail.unlink_asset'))}"
                                onclick="unlinkAsset(${a.link_id})">&times;</button>
                    </div>`).join('');
            } catch (e) {
                list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.assets_load_failed')) + '</div>';
            }
        }

        /**
         * What to call a piece of equipment.
         *
         * A hostname is the usual answer and a SIM card does not have one, so
         * the fallbacks matter: an asset tag, a serial, or the make and model.
         * Falling through to a bare id would be a row nobody can identify.
         */
        function assetLabel(a) {
            return a.hostname
                || a.asset_tag
                || a.service_tag
                || [a.manufacturer, a.model].filter(Boolean).join(' ')
                || ('#' + a.asset_id);
        }

        async function saveAssetReference(linkId, value) {
            try {
                await fetch(CONTRACTS_API + 'save_contract_asset.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ link_id: linkId, reference: value })
                });
            } catch (e) { /* the field keeps what was typed; the next load corrects it */ }
        }

        /** #615: delete this contract, after saying exactly what goes with it. */
        async function deleteContract() {
            const okToGo = typeof window.showConfirm === 'function'
                ? await window.showConfirm({
                      title: window.t('contracts.detail.delete_title'),
                      message: window.t('contracts.detail.delete_message'),
                      okLabel: window.t('contracts.actions.delete'), okClass: 'danger'
                  })
                : confirm(window.t('contracts.detail.delete_message'));
            if (!okToGo) return;
            try {
                const resp = await fetch(CONTRACTS_API + 'delete_contract.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: parseInt(contractId, 10) })
                });
                const data = await resp.json();
                if (!data.success) { showToast(data.error || window.t('contracts.detail.delete_failed'), 'error'); return; }
                window.location.href = 'index.php';
            } catch (e) {
                showToast(window.t('contracts.detail.delete_failed'), 'error');
            }
        }

        async function unlinkAsset(linkId) {
            // Says what it does. "Remove" next to a piece of equipment reads as
            // "delete the equipment" to enough people to be worth a sentence.
            const okToGo = typeof window.showConfirm === 'function'
                ? await window.showConfirm({
                      title: window.t('contracts.detail.unlink_asset'),
                      message: window.t('contracts.detail.unlink_asset_message'),
                      okLabel: window.t('contracts.detail.unlink_asset'), okClass: 'danger'
                  })
                : confirm(window.t('contracts.detail.unlink_asset_message'));
            if (!okToGo) return;

            try {
                const resp = await fetch(CONTRACTS_API + 'delete_contract_asset.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ link_id: linkId })
                });
                const data = await resp.json();
                if (!data.success) { showToast(data.error || window.t('contracts.detail.assets_load_failed'), 'error'); return; }
                loadRelatedAssets();
            } catch (e) {
                showToast(window.t('contracts.detail.assets_load_failed'), 'error');
            }
        }

        // ── The equipment report: one report, three ways out (Ed) ────────────
        //
        // ⚠️ All three show the SAME rows, and all three are filtered to what
        // the person asking can see. A report is not a way around the company
        // filter on the panel above.
        //
        // "PDF" means printing to one, as asset handover and the RFP preview
        // already do. There is no PDF library in this stack, and adding one to
        // lay out a six-column table would be a dependency to maintain forever
        // in exchange for a button every browser already has.
        function openReportModal() {
            document.getElementById('reportPdf').href = 'equipment-report.php?id=' + contractId + '&print=1';
            document.getElementById('reportEmailTo').value = '';
            document.getElementById('reportEmailBtn').disabled = false;

            // Say how many rows before they choose. An empty report emailed to a
            // supplier is worse than not sending one, and this is the last
            // moment anybody can notice.
            const count = document.querySelectorAll('#equipment .related-item--asset').length;
            document.getElementById('reportCount').textContent =
                count ? window.t('contracts.report.count', { n: count })
                      : window.t('contracts.report.count_none');

            document.getElementById('reportModal').classList.add('active');
        }

        function closeReportModal() {
            document.getElementById('reportModal').classList.remove('active');
        }

        async function downloadEquipmentCsv() {
            try {
                const resp = await fetch(CONTRACTS_API + 'get_contract_assets.php?contract_id=' + contractId);
                const data = await resp.json();
                if (!data.success) { showToast(data.error || window.t('contracts.detail.assets_load_failed'), 'error'); return; }

                const head = ['contracts.report.col_equipment', 'contracts.report.col_type',
                              'contracts.report.col_serial', 'contracts.report.col_tag',
                              'contracts.report.col_location', 'contracts.report.col_reference']
                             .map(k => window.t(k));

                // ⚠️ Every field is quoted and its own quotes doubled. A model
                // name with a comma in it is not exotic, and an unquoted one
                // silently shifts every column after it.
                const cell = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
                const rows = [head.map(cell).join(',')];
                (data.assets || []).forEach(a => rows.push([
                    assetLabel(a), a.type_name, a.service_tag, a.asset_tag, a.location_name, a.reference
                ].map(cell).join(',')));

                // The BOM is what makes Excel read UTF-8 rather than guessing at
                // the local codepage and mangling every accented location name.
                const blob = new Blob(['\uFEFF' + rows.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
                const url  = URL.createObjectURL(blob);
                const a    = document.createElement('a');
                a.href = url;
                a.download = ((currentContract && currentContract.contract_number) || 'contract')
                             .replace(/[^a-zA-Z0-9 _-]/g, '') + '-equipment.csv';
                a.click();
                URL.revokeObjectURL(url);
                closeReportModal();
            } catch (e) {
                showToast(window.t('contracts.detail.assets_load_failed'), 'error');
            }
        }

        async function emailEquipmentReport() {
            const btn = document.getElementById('reportEmailBtn');
            const to  = document.getElementById('reportEmailTo').value.trim();
            btn.disabled = true;
            try {
                const resp = await fetch(CONTRACTS_API + 'email_equipment_report.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ contract_id: contractId, to: to })
                });
                const data = await resp.json();
                if (!data.success) { showToast(data.error || window.t('contracts.report.email_failed'), 'error'); btn.disabled = false; return; }
                showToast(window.t('contracts.report.email_sent', { email: data.sent_to }), 'success');
                closeReportModal();
            } catch (e) {
                showToast(window.t('contracts.report.email_failed'), 'error');
                btn.disabled = false;
            }
        }

        // ── The picker ───────────────────────────────────────────────────────
        let assetPickerTimer = null;

        function openAssetPicker() {
            document.getElementById('assetPickerModal').classList.add('active');
            const box = document.getElementById('assetPickerSearch');
            box.value = '';
            box.focus();
            searchLinkableAssets();
        }

        function closeAssetPicker() {
            document.getElementById('assetPickerModal').classList.remove('active');
        }

        function assetPickerInput() {
            clearTimeout(assetPickerTimer);
            assetPickerTimer = setTimeout(searchLinkableAssets, 200);
        }

        async function searchLinkableAssets() {
            const results = document.getElementById('assetPickerResults');
            const q = document.getElementById('assetPickerSearch').value.trim();
            try {
                const resp = await fetch(CONTRACTS_API + 'search_contract_assets.php?contract_id=' + contractId
                                         + '&q=' + encodeURIComponent(q));
                const data = await resp.json();
                if (!data.success || !data.assets.length) {
                    results.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.no_assets_found')) + '</div>';
                    return;
                }
                results.innerHTML = data.assets.map(a => `
                    <button type="button" class="asset-pick" onclick="linkAsset(${a.asset_id})">
                        <span class="asset-pick-name">${escapeHtml(assetLabel(a))}</span>
                        <span class="asset-pick-meta">
                            ${a.type_name ? escapeHtml(a.type_name) : ''}
                            ${a.type_name && a.location_name ? ' • ' : ''}
                            ${a.location_name ? escapeHtml(a.location_name) : ''}
                        </span>
                    </button>`).join('');
            } catch (e) {
                results.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.assets_load_failed')) + '</div>';
            }
        }

        async function linkAsset(assetId) {
            try {
                const resp = await fetch(CONTRACTS_API + 'save_contract_asset.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ contract_id: contractId, asset_id: assetId })
                });
                const data = await resp.json();
                if (!data.success) { showToast(data.error || window.t('contracts.detail.assets_load_failed'), 'error'); return; }
                closeAssetPicker();
                loadRelatedAssets();
            } catch (e) {
                showToast(window.t('contracts.detail.assets_load_failed'), 'error');
            }
        }

        /** GH #577: the licences linked to this contract, from Software's own list endpoint. */
        async function loadRelatedLicences() {
            const list = document.getElementById('relatedLicencesList');
            if (!list) return;
            try {
                const resp = await fetch('../api/software/get_licences.php?contract_id=' + encodeURIComponent(contractId));
                const data = await resp.json();
                const rows = data.success ? (data.licences || []).filter(l => String(l.contract_id) === String(contractId)) : null;
                list.className = '';
                if (rows === null) {
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.licences_load_failed')) + '</div>';
                    return;
                }
                if (!rows.length) {
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.no_related_licences')) + '</div>';
                    return;
                }
                list.innerHTML = rows.map(l => `<div class="related-item">
                        <a href="../software/licences/?licence=${Number(l.id)}">${escapeHtml(l.app_name || '')}</a>
                        <span class="related-pill ${escapeHtml(String(l.status || '').toLowerCase())}">${escapeHtml(l.status || '')}</span>
                        <span class="meta">
                            ${escapeHtml(l.licence_type || l.licence_term || '')}${l.quantity != null ? '<span class="meta-sep">•</span>' + escapeHtml(window.t('contracts.detail.licence_seats', { n: l.quantity })) : ''}
                            ${l.renewal_date ? '<span class="meta-sep">•</span>' + escapeHtml(window.t('contracts.detail.licence_renews')) + ' ' + formatDate(l.renewal_date) : ''}
                        </span>
                    </div>`).join('');
            } catch (e) {
                list.className = '';
                list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.licences_load_failed')) + '</div>';
            }
        }

        async function loadRelatedTasks() {
            const list = document.getElementById('relatedTasksList');
            try {
                const resp = await fetch(TASKS_API + 'list.php?filter=contract&contract_id=' + contractId);
                const data = await resp.json();
                if (!data.success) {
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.tasks_load_failed')) + '</div>';
                    return;
                }
                if (!data.tasks.length) {
                    list.className = '';
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.no_related_tasks')) + '</div>';
                    return;
                }
                list.className = '';
                list.innerHTML = data.tasks.map(t => {
                    const statusClass = (t.status || '').toLowerCase().replace(/\s+/g, '-');
                    return `<div class="related-item">
                        <a href="../tasks/index.php?task=${t.id}">${escapeHtml(t.title)}</a>
                        <span class="related-pill ${statusClass}">${escapeHtml(t.status || '')}</span>
                        <span class="meta">
                            ${t.analyst_name ? escapeHtml(t.analyst_name) : (t.team_name ? escapeHtml(t.team_name) : escapeHtml(window.t('contracts.detail.unassigned')))}
                            ${t.due_date ? '<span class="meta-sep">•</span>' + escapeHtml(window.t('contracts.detail.due_prefix')) + ' ' + formatDate(t.due_date) : ''}
                        </span>
                    </div>`;
                }).join('');
            } catch (e) {
                list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.tasks_load_failed')) + '</div>';
            }
        }

        async function loadRelatedEvents() {
            const list = document.getElementById('relatedEventsList');
            try {
                const resp = await fetch(CALENDAR_API + 'get_events.php?contract_id=' + contractId);
                const data = await resp.json();
                if (!data.success) {
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.events_load_failed')) + '</div>';
                    return;
                }
                if (!data.events.length) {
                    list.className = '';
                    list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.no_related_events')) + '</div>';
                    return;
                }
                list.className = '';
                list.innerHTML = data.events.map(e => {
                    const dot = e.category_color ? `<span class="related-cat-dot" style="background:${escapeHtml(e.category_color)}"></span>` : '';
                    return `<div class="related-item">
                        <a href="../calendar/index.php?event=${e.id}">${dot}${escapeHtml(e.title)}</a>
                        <span class="meta">
                            ${formatDateTime(e.start_datetime, e.all_day)}
                            ${e.category_name ? '<span class="meta-sep">•</span>' + escapeHtml(e.category_name) : ''}
                        </span>
                    </div>`;
                }).join('');
            } catch (err) {
                list.innerHTML = '<div class="related-empty">' + escapeHtml(window.t('contracts.detail.events_load_failed')) + '</div>';
            }
        }

        function formatDateTime(dtStr, allDay) {
            if (!dtStr) return '-';
            const d = new Date(dtStr.replace(' ', 'T'));
            if (allDay) return fmtNaiveDate(d);
            return fmtNaiveDateTime(d);
        }

        // Modals
        async function openTaskModal() {
            // Lazy-load analyst & team lists
            if (!analystOptions.length) {
                try {
                    const [aResp, tResp] = await Promise.all([
                        fetch(TASKS_API + 'list.php?analysts=1'),
                        fetch(TASKS_API + 'list.php?teams=1')
                    ]);
                    const aData = await aResp.json();
                    const tData = await tResp.json();
                    if (aData.success) analystOptions = aData.analysts;
                    if (tData.success) teamOptions = tData.teams;
                } catch (e) {
                    showToast(window.t('contracts.detail.toast_assignee_load_failed'), 'error');
                    return;
                }
            }

            const c = currentContract;
            const titleDefault = window.t('contracts.detail.task_title_default', { number: c.contract_number, title: c.title });
            const dueDefault = c.notice_date || c.contract_end || '';
            // Default assignee = contract owner if present
            const assigneeDefault = c.contract_owner_id || '';

            document.getElementById('taskTitle').value = titleDefault;
            document.getElementById('taskDescription').value = window.t('contracts.detail.linked_description', { number: c.contract_number, title: c.title }) + partySuffix(c);
            document.getElementById('taskDueDate').value = dueDefault ? dueDefault.substring(0, 10) : '';
            document.getElementById('taskPriority').value = 'Medium';
            document.getElementById('taskStatus').value = 'To Do';

            const analystSel = document.getElementById('taskAnalyst');
            analystSel.innerHTML = '<option value="">' + escapeHtml(window.t('contracts.detail.unassigned')) + '</option>' +
                analystOptions.map(a => `<option value="${a.id}" ${a.id == assigneeDefault ? 'selected' : ''}>${escapeHtml(a.name)}</option>`).join('');

            const teamSel = document.getElementById('taskTeam');
            teamSel.innerHTML = '<option value="">' + escapeHtml(window.t('contracts.detail.no_team')) + '</option>' +
                teamOptions.map(t => `<option value="${t.id}">${escapeHtml(t.name)}</option>`).join('');

            document.getElementById('taskModal').classList.add('active');
        }

        function closeTaskModal() {
            document.getElementById('taskModal').classList.remove('active');
        }

        async function saveTask() {
            const btn = document.getElementById('taskSaveBtn');
            const title = document.getElementById('taskTitle').value.trim();
            if (!title) {
                showToast(window.t('contracts.detail.toast_title_required'), 'error');
                return;
            }
            btn.disabled = true;
            try {
                const resp = await fetch(TASKS_API + 'save.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        title: title,
                        description: document.getElementById('taskDescription').value,
                        status: document.getElementById('taskStatus').value,
                        priority: document.getElementById('taskPriority').value,
                        due_date: document.getElementById('taskDueDate').value || null,
                        assigned_analyst_id: document.getElementById('taskAnalyst').value || null,
                        assigned_team_id: document.getElementById('taskTeam').value || null,
                        contract_id: contractId
                    })
                });
                const data = await resp.json();
                if (data.success) {
                    showToast(window.t('contracts.detail.toast_task_created'), 'success');
                    closeTaskModal();
                    loadRelatedTasks();
                } else {
                    showToast(window.t('contracts.detail.error_prefix') + ' ' + (data.error || window.t('contracts.detail.save_failed')), 'error');
                }
            } catch (e) {
                showToast(window.t('contracts.detail.toast_task_save_failed'), 'error');
            } finally {
                btn.disabled = false;
            }
        }

        async function openEventModal() {
            if (!categoryOptions.length) {
                try {
                    const resp = await fetch(CALENDAR_API + 'get_categories.php?active_only=1');
                    const data = await resp.json();
                    if (data.success) categoryOptions = data.categories;
                } catch (e) {
                    showToast(window.t('contracts.detail.toast_categories_load_failed'), 'error');
                    return;
                }
            }

            const c = currentContract;
            const dateDefault = c.contract_end || c.notice_date || '';
            const titleDefault = `${c.contract_number} — ${c.title}`;

            document.getElementById('eventTitle').value = titleDefault;
            document.getElementById('eventDescription').value = window.t('contracts.detail.linked_description', { number: c.contract_number, title: c.title }) + partySuffix(c);
            document.getElementById('eventStart').value = dateDefault ? dateDefault.substring(0, 10) : '';
            document.getElementById('eventAllDay').checked = true;
            document.getElementById('eventLocation').value = '';

            const catSel = document.getElementById('eventCategory');
            catSel.innerHTML = '<option value="">' + escapeHtml(window.t('contracts.detail.no_category')) + '</option>' +
                categoryOptions.map(cat => `<option value="${cat.id}">${escapeHtml(cat.name)}</option>`).join('');

            updateEventStartType();
            document.getElementById('eventModal').classList.add('active');
        }

        function closeEventModal() {
            document.getElementById('eventModal').classList.remove('active');
        }

        function updateEventStartType() {
            const allDay = document.getElementById('eventAllDay').checked;
            document.getElementById('eventStart').type = allDay ? 'date' : 'datetime-local';
        }

        async function saveEvent() {
            const btn = document.getElementById('eventSaveBtn');
            const title = document.getElementById('eventTitle').value.trim();
            const start = document.getElementById('eventStart').value;
            if (!title) {
                showToast(window.t('contracts.detail.toast_title_required'), 'error');
                return;
            }
            if (!start) {
                showToast(window.t('contracts.detail.toast_start_required'), 'error');
                return;
            }
            const allDay = document.getElementById('eventAllDay').checked;
            // Calendar API expects 'YYYY-MM-DD HH:MM:SS'. For date-only, default to start of day.
            const startDateTime = allDay ? start + ' 00:00:00' : start.replace('T', ' ') + ':00';

            btn.disabled = true;
            try {
                const resp = await fetch(CALENDAR_API + 'save_event.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        title: title,
                        description: document.getElementById('eventDescription').value,
                        category_id: document.getElementById('eventCategory').value || null,
                        start_datetime: startDateTime,
                        end_datetime: startDateTime,
                        all_day: allDay,
                        location: document.getElementById('eventLocation').value,
                        contract_id: contractId
                    })
                });
                const data = await resp.json();
                if (data.success) {
                    showToast(window.t('contracts.detail.toast_event_added'), 'success');
                    closeEventModal();
                    loadRelatedEvents();
                } else {
                    showToast(window.t('contracts.detail.error_prefix') + ' ' + (data.error || window.t('contracts.detail.save_failed')), 'error');
                }
            } catch (e) {
                showToast(window.t('contracts.detail.toast_event_save_failed'), 'error');
            } finally {
                btn.disabled = false;
            }
        }
    </script>

    <!-- Equipment report: the same report, three ways out (Ed) -->
    <div class="cv-modal-overlay" id="reportModal">
        <div class="cv-modal">
            <div class="cv-modal-header">
                <h3><?php echo htmlspecialchars(t('contracts.report.button')); ?></h3>
            </div>
            <div class="cv-modal-body">
                <p class="cr-count" id="reportCount"></p>

                <a class="cr-choice" id="reportPdf" target="_blank" rel="noopener">
                    <svg class="cr-choice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>
                    <span>
                        <span class="cr-choice-name"><?php echo htmlspecialchars(t('contracts.report.opt_pdf')); ?></span>
                        <span class="cr-choice-desc"><?php echo htmlspecialchars(t('contracts.report.opt_pdf_desc')); ?></span>
                    </span>
                </a>

                <button type="button" class="cr-choice" onclick="downloadEquipmentCsv()">
                    <svg class="cr-choice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/></svg>
                    <span>
                        <span class="cr-choice-name"><?php echo htmlspecialchars(t('contracts.report.opt_csv')); ?></span>
                        <span class="cr-choice-desc"><?php echo htmlspecialchars(t('contracts.report.opt_csv_desc')); ?></span>
                    </span>
                </button>

                <div class="cr-choice" style="cursor:default;display:block;">
                    <span class="cr-choice-name"><?php echo htmlspecialchars(t('contracts.report.opt_email')); ?></span>
                    <span class="cr-choice-desc"><?php echo htmlspecialchars(t('contracts.report.opt_email_desc')); ?></span>
                    <div class="cr-email-row">
                        <input type="email" id="reportEmailTo" autocomplete="off"
                               placeholder="<?php echo htmlspecialchars(t('contracts.report.email_placeholder')); ?>">
                        <button type="button" id="reportEmailBtn" onclick="emailEquipmentReport()"><?php echo htmlspecialchars(t('contracts.report.send')); ?></button>
                    </div>
                </div>
            </div>
            <div class="cv-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeReportModal()"><?php echo htmlspecialchars(t('common.close')); ?></button>
            </div>
        </div>
    </div>

    <!-- Link equipment to this contract (discussion #106) -->
    <div class="cv-modal-overlay" id="assetPickerModal">
        <div class="cv-modal">
            <div class="cv-modal-header">
                <h3><?php echo htmlspecialchars(t('contracts.detail.asset_picker_title')); ?></h3>
            </div>
            <div class="cv-modal-body">
                <div class="form-group">
                    <input type="text" id="assetPickerSearch" autocomplete="off"
                           oninput="assetPickerInput()"
                           placeholder="<?php echo htmlspecialchars(t('contracts.detail.asset_search_placeholder')); ?>">
                </div>
                <div id="assetPickerResults" class="asset-pick-results"></div>
            </div>
            <div class="cv-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeAssetPicker()"><?php echo htmlspecialchars(t('common.close')); ?></button>
            </div>
        </div>
    </div>

    <!-- Create Task Modal -->
    <div class="cv-modal-overlay" id="taskModal">
        <div class="cv-modal">
            <div class="cv-modal-header">
                <h3><?php echo htmlspecialchars(t('contracts.detail.task_modal_title')); ?></h3>
            </div>
            <div class="cv-modal-body">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('contracts.detail.field_title')); ?></label>
                    <input type="text" id="taskTitle" />
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('contracts.detail.field_description')); ?></label>
                    <textarea id="taskDescription"></textarea>
                </div>
                <div class="cv-modal-row">
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('contracts.detail.field_assignee')); ?></label>
                        <select id="taskAnalyst"></select>
                    </div>
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('contracts.detail.field_team')); ?></label>
                        <select id="taskTeam"></select>
                    </div>
                </div>
                <div class="cv-modal-row">
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('contracts.detail.field_due_date')); ?></label>
                        <input type="date" id="taskDueDate" />
                    </div>
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('contracts.detail.field_priority')); ?></label>
                        <select id="taskPriority">
                            <option value="Low"><?php echo htmlspecialchars(t('contracts.priority.low')); ?></option>
                            <option value="Medium" selected><?php echo htmlspecialchars(t('contracts.priority.medium')); ?></option>
                            <option value="High"><?php echo htmlspecialchars(t('contracts.priority.high')); ?></option>
                            <option value="Urgent"><?php echo htmlspecialchars(t('contracts.priority.urgent')); ?></option>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('contracts.detail.status')); ?></label>
                    <select id="taskStatus">
                        <option value="To Do" selected><?php echo htmlspecialchars(t('contracts.task_status.todo')); ?></option>
                        <option value="In Progress"><?php echo htmlspecialchars(t('contracts.task_status.in_progress')); ?></option>
                        <option value="Blocked"><?php echo htmlspecialchars(t('contracts.task_status.blocked')); ?></option>
                        <option value="Done"><?php echo htmlspecialchars(t('contracts.task_status.done')); ?></option>
                    </select>
                </div>
            </div>
            <div class="cv-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeTaskModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="taskSaveBtn" onclick="saveTask()"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <!-- Create Event Modal -->
    <div class="cv-modal-overlay" id="eventModal">
        <div class="cv-modal">
            <div class="cv-modal-header">
                <h3><?php echo htmlspecialchars(t('contracts.detail.event_modal_title')); ?></h3>
            </div>
            <div class="cv-modal-body">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('contracts.detail.field_title')); ?></label>
                    <input type="text" id="eventTitle" />
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('contracts.detail.field_description')); ?></label>
                    <textarea id="eventDescription"></textarea>
                </div>
                <div class="form-group checkbox-row">
                    <input type="checkbox" id="eventAllDay" checked onchange="updateEventStartType()" />
                    <label for="eventAllDay"><?php echo htmlspecialchars(t('contracts.detail.field_all_day')); ?></label>
                </div>
                <div class="cv-modal-row">
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('contracts.detail.field_start')); ?></label>
                        <input type="date" id="eventStart" />
                    </div>
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('contracts.detail.field_category')); ?></label>
                        <select id="eventCategory"></select>
                    </div>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('contracts.detail.field_location')); ?></label>
                    <input type="text" id="eventLocation" />
                </div>
            </div>
            <div class="cv-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeEventModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="eventSaveBtn" onclick="saveEvent()"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>
    <script>window.CT_SHOW_DOMAINS = <?php echo $ctShowDomains ? 'true' : 'false'; ?>; window.CT_SHOW_PROJECTS = <?php echo $ctShowProjects ? 'true' : 'false'; ?>; window.CT_SHOW_POS = <?php echo $ctShowPos ? 'true' : 'false'; ?>; /* 7.0.0 */ /* GH #217 */ window.CT_SHOW_ASSETS = <?php echo $ctShowAssets ? 'true' : 'false'; ?>; window.CT_SHOW_TASKS = <?php echo $ctShowTasks ? 'true' : 'false'; ?>; window.CT_SHOW_CALENDAR = <?php echo $ctShowCalendar ? 'true' : 'false'; ?>; window.CT_SHOW_SOFTWARE = <?php echo $ctShowSoftware ? 'true' : 'false'; ?>; /* GH #577 */ window.CT_BASE = <?php echo json_encode(BASE_URL); ?>;</script>
    <script src="../assets/js/domain-links.js?v=2"></script>
    <script src="../assets/js/project-links.js?v=1"></script>
    <script src="../assets/js/po-links.js?v=4"></script>
    <?php require_once __DIR__ . '/../includes/contracts/dp_fields.php'; echo contractDpBootstrap(); /* GH #569 */ ?>
    <script src="../assets/js/contract-dp.js?v=2"></script>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
