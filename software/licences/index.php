<?php
/**
 * Software Licences - Manage software licence records
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
require_once '../../includes/money.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('software');
// GH #437: a read-only analyst sees the seats but is not offered to change them.
$swReadOnly = analystModuleLevel(connectToDatabase(), (int)$_SESSION['analyst_id'], 'software') === 'read';

$current_page = 'licences';
$path_prefix = '../../';
$translationNamespaces = ['common', 'software'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('software', t('software.nav.licences'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../../assets/js/money.js?v=1"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        /* Module accent (indigo). */
        body { --accent: var(--sw-accent, #5c6bc0); --accent-hover: var(--sw-accent-hover, #3f51b5); }
        .licence-container {
            display: flex;
            flex-direction: column;
            flex: 1;
            overflow: hidden;
            background-color: var(--surface, #fff);
        }

        .licence-toolbar {
            padding: 15px var(--space-5, 20px);
            border-bottom: 1px solid var(--border, #e0e0e0);
            background-color: var(--surface-2, #f8f9fa);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .licence-toolbar h3 {
            margin: 0;
            font-size: var(--font-size-xl, 16px);
            color: var(--text, #333);
        }

        .toolbar-right {
            display: flex;
            align-items: center;
            gap: var(--space-3, 12px);
        }

        .search-box {
            width: 300px;
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            box-sizing: border-box;
        }

        .search-box:focus {
            outline: none;
            border-color: var(--sw-accent, #5c6bc0);
            box-shadow: 0 0 0 2px rgba(92, 107, 192, 0.15);
        }

        .licence-count {
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #888);
            white-space: nowrap;
        }

        .btn {
            padding: var(--space-2, 8px) var(--space-4, 16px);
            border: none;
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: background-color 0.15s;
        }

        .btn-primary {
            background: var(--sw-accent, #5c6bc0);
            color: #fff;
        }

        .btn-primary:hover {
            background: var(--sw-accent-hover, #3f51b5);
        }

        .btn-secondary {
            background: var(--surface-hover, #f5f5f5);
            color: var(--text, #333);
            border: 1px solid var(--border, #ddd);
        }

        .btn-secondary:hover {
            background: var(--border-soft, #eee);
        }

        .btn-danger {
            background: #dc3545;
            color: #fff;
        }

        .btn-danger:hover {
            background: #c82333;
        }

        .btn-export {
            background: var(--sw-accent, #5c6bc0);
            color: white;
            font-size: var(--font-size-md, 13px);
            padding: var(--space-2, 8px) 14px;
        }

        .btn-export:hover {
            background: var(--sw-accent-hover, #3f51b5);
        }

        .licence-table-container {
            flex: 1;
            overflow-y: auto;
        }

        .licence-table {
            width: 100%;
            border-collapse: collapse;
        }

        .licence-table thead th {
            position: sticky;
            top: 0;
            background-color: var(--surface-2, #f8f9fa);
            padding: var(--space-3, 12px) var(--space-5, 20px);
            text-align: left;
            font-weight: 600;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #555);
            border-bottom: 2px solid var(--border, #e0e0e0);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            cursor: pointer;
            user-select: none;
            z-index: 1;
        }

        .licence-table thead th:hover {
            background-color: var(--border-soft, #eee);
        }

        .licence-table thead th.sort-active {
            color: var(--sw-accent, #5c6bc0);
        }

        .licence-table thead th .sort-icon {
            margin-left: var(--space-1, 4px);
            font-size: var(--font-size-xs, 11px);
        }

        .licence-table tbody tr {
            cursor: pointer;
            transition: background-color 0.15s;
        }

        .licence-table tbody tr:hover {
            background-color: var(--surface-hover, #f5f5f5);
        }

        .licence-table tbody td {
            padding: 10px var(--space-5, 20px);
            border-bottom: 1px solid var(--border-soft, #eee);
            font-size: var(--font-size-lg, 14px);
            color: var(--text, #333);
        }

        .type-badge {
            display: inline-block;
            background-color: var(--sw-accent-soft, #e8eaf6);
            color: var(--sw-accent-hover, #3f51b5);
            padding: 2px 10px;
            border-radius: 12px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
        }

        .status-active {
            display: inline-block;
            background: #e8f5e9;
            color: #2e7d32;
            padding: 2px 10px;
            border-radius: 12px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
        }

        .status-expired {
            display: inline-block;
            background: #f5f5f5;
            color: #999;
            padding: 2px 10px;
            border-radius: 12px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
        }

        .status-cancelled {
            display: inline-block;
            background: #fce4ec;
            color: #c62828;
            padding: 2px 10px;
            border-radius: 12px;
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
        }

        .renewal-overdue {
            color: #dc3545;
            font-weight: 600;
        }

        .renewal-warning {
            color: #f57c00;
            font-weight: 600;
        }

        .renewal-ok {
            color: #2e7d32;
        }
        /* How long the licence lasts, beside how it is counted (5.11.0) */
        .term-badge {
            display: inline-block;
            margin-left: var(--space-1, 4px);
            padding: 2px 10px;
            border-radius: 12px;
            font-size: var(--font-size-sm, 12px);
            border: 1px solid var(--border, #ddd);
            color: var(--text-muted, #666);
            background: var(--surface, #fff);
        }
        .type-unset { color: var(--text-faint, #999); font-style: italic; }
        .no-renewal { color: var(--text-muted, #666); }
        .field-hint { display: block; margin-top: 6px; color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); line-height: 1.5; }

        /* Modal overlay */
        .detail-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 1000;
            align-items: flex-start;
            justify-content: center;
            padding: 60px var(--space-5, 20px);
        }

        .detail-overlay.open {
            display: flex;
        }

        .detail-box {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            width: 100%;
            max-width: 650px;
            max-height: 80vh;
            display: flex;
            flex-direction: column;
            box-shadow: 0 8px 30px var(--shadow, rgba(0, 0, 0, 0.2));
        }

        .detail-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: var(--space-5, 20px) var(--space-6, 24px);
            border-bottom: 1px solid var(--border, #e0e0e0);
            background: linear-gradient(135deg, var(--sw-accent, #5c6bc0), var(--sw-accent-hover, #3f51b5));
            border-radius: var(--radius-lg, 8px) var(--radius-lg, 8px) 0 0;
            color: white;
        }

        .detail-header h3 {
            margin: 0;
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
        }

        .detail-close {
            background: rgba(255, 255, 255, 0.2);
            border: none;
            color: white;
            font-size: var(--font-size-3xl, 20px);
            cursor: pointer;
            width: 32px;
            height: 32px;
            border-radius: var(--radius-sm, 4px);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .detail-close:hover {
            background: rgba(255, 255, 255, 0.3);
        }

        .detail-body {
            flex: 1;
            overflow-y: auto;
            padding: var(--space-5, 20px) var(--space-6, 24px);
        }

        .form-group {
            margin-bottom: var(--space-4, 16px);
        }

        .form-row {
            display: flex;
            gap: var(--space-4, 16px);
        }

        .form-row .form-group {
            flex: 1;
        }

        .form-label {
            display: block;
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            color: var(--text, #333);
            margin-bottom: 6px;
        }

        .form-input,
        .form-textarea {
            width: 100%;
            padding: 9px var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            box-sizing: border-box;
            font-family: inherit;
        }

        .form-input:focus,
        .form-textarea:focus {
            outline: none;
            border-color: var(--sw-accent, #5c6bc0);
            box-shadow: 0 0 0 2px rgba(92, 107, 192, 0.15);
        }

        .form-textarea {
            resize: vertical;
            min-height: 70px;
        }

        .modal-footer {
            padding: 15px var(--space-6, 24px);
            border-top: 1px solid var(--border, #e0e0e0);
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: var(--surface-2, #f8f9fa);
            border-radius: 0 0 var(--radius-lg, 8px) var(--radius-lg, 8px);
        }

        .modal-footer-right {
            display: flex;
            gap: 10px;
        }

        .loading-spinner {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 60px;
        }

        .spinner {
            width: 30px;
            height: 30px;
            border: 3px solid var(--border-soft, #f3f3f3);
            border-top: 3px solid var(--sw-accent, #5c6bc0);
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .empty-state {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 60px;
            color: var(--text-dim, #888);
            font-size: var(--font-size-lg, 14px);
            gap: var(--space-3, 12px);
        }

        .empty-state svg {
            color: var(--text-faint, #ccc);
        }

        .publisher-text {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
        }

        .cost-text {
            font-weight: 500;
        }
        /* GH #437: licence seats */
        .seats-over { color: var(--danger-text, #b91c1c); font-weight: 600; }
        .seats-panel { margin-top: var(--space-4, 16px); border-top: 1px solid var(--border, #e0e0e0); padding-top: var(--space-3, 12px); }
        .seats-head { display: flex; align-items: baseline; justify-content: space-between; gap: var(--space-2, 8px); }
        .seats-count { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        .seats-count.seats-over { color: var(--danger-text, #b91c1c); }
        .seats-warn { margin: 6px 0; padding: 6px 10px; border-radius: var(--radius-md, 6px); background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); font-size: var(--font-size-md, 13px); }
        .seats-note { color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); margin: 6px 0; }
        .seat-row { display: flex; align-items: center; gap: 10px; padding: 6px 0; border-bottom: 1px solid var(--border-soft, #eef0f3); font-size: var(--font-size-md, 13px); }
        .seat-kind { flex: 0 0 auto; font-size: var(--font-size-xs, 11px); padding: 1px 6px; border-radius: 3px; background: var(--border-soft, #eef0f3); color: var(--text-muted, #666); }
        .seat-name { flex: 1; min-width: 0; }
        .seat-detail { display: block; color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); }
        .seat-since { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); white-space: nowrap; }
        .seat-add { display: flex; gap: var(--space-2, 8px); margin-top: var(--space-2, 8px); }
        .seat-add select { flex: 0 0 auto; width: auto; }
        .seat-search { position: relative; flex: 1; }
        .seat-results { display: none; position: absolute; top: 100%; left: 0; right: 0; z-index: 10; max-height: 220px; overflow-y: auto;
            background: var(--surface, #fff); border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15); }
        .seat-results.open { display: block; }
        .seat-result { padding: var(--space-2, 8px) var(--space-3, 12px); cursor: pointer; font-size: var(--font-size-md, 13px); border-bottom: 1px solid var(--border-soft, #f0f0f0); }
        .seat-result:hover { background: var(--surface-hover, #f5f5f5); }
        .seat-none { cursor: default; color: var(--text-dim, #888); }
        .seat-history { margin-top: 10px; font-size: var(--font-size-md, 13px); }
        /* GH #578: the groups that fill the licence, under its seats. */
        .seat-groups { margin-top: var(--space-3, 12px); padding-top: var(--space-3, 12px); border-top: 1px dashed var(--border, #e0e0e0); }
        .seat-history summary { cursor: pointer; color: var(--text-muted, #666); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body>
    <?php include '../includes/header.php'; ?>

    <div class="main-container licence-container">
        <div class="licence-toolbar">
            <div class="email-list-title-wrap">
                <h3><?php echo htmlspecialchars(t('software.licences.heading')); ?></h3>
                <?php /* The filter a Watchtower link opened the list with (discussion #388) - shown so a short list is never a mystery. */ ?>
                <span class="view-filter-chips" id="watchFilterChips"></span>
            </div>
            <div class="toolbar-right">
                <input type="text" class="search-box" id="licenceSearch"
                       placeholder="<?php echo htmlspecialchars(t('software.licences.search')); ?>" autocomplete="off"
                       oninput="searchLicences()">
                <span class="licence-count" id="licenceCount"></span>
                <button class="btn btn-export" onclick="exportLicencesCSV()">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <?php echo htmlspecialchars(t('software.licences.export_csv')); ?>
                </button>
                <button class="btn btn-primary" onclick="openLicenceModal()"><?php echo htmlspecialchars(t('software.licences.add')); ?></button>
            </div>
        </div>
        <div class="licence-table-container">
            <table class="licence-table">
                <thead>
                    <tr>
                        <th onclick="sortBy('app_name')" id="thApp">
                            <?php echo htmlspecialchars(t('software.licences.col_application')); ?> <span class="sort-icon">&#9650;</span>
                        </th>
                        <th onclick="sortBy('licence_type')" id="thType">
                            <?php echo htmlspecialchars(t('software.licences.col_type')); ?> <span class="sort-icon"></span>
                        </th>
                        <th onclick="sortBy('quantity')" id="thQty">
                            <?php echo htmlspecialchars(t('software.licences.col_qty')); ?> <span class="sort-icon"></span>
                        </th>
                        <th onclick="sortBy('seats_used')" id="thUsed">
                            <?php echo htmlspecialchars(t('software.seats.col_used')); ?> <span class="sort-icon"></span>
                        </th>
                        <th onclick="sortBy('renewal_date')" id="thRenewal">
                            <?php echo htmlspecialchars(t('software.licences.col_renewal')); ?> <span class="sort-icon"></span>
                        </th>
                        <th onclick="sortBy('status')" id="thStatus">
                            <?php echo htmlspecialchars(t('software.licences.col_status')); ?> <span class="sort-icon"></span>
                        </th>
                        <th onclick="sortBy('cost')" id="thCost">
                            <?php echo htmlspecialchars(t('software.licences.col_cost')); ?> <span class="sort-icon"></span>
                        </th>
                    </tr>
                </thead>
                <tbody id="licenceTableBody">
                    <tr><td colspan="6">
                        <div class="loading-spinner"><div class="spinner"></div></div>
                    </td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Add/Edit Licence Modal -->
    <div class="detail-overlay" id="licenceOverlay" onclick="if(event.target===this)closeLicenceModal()">
        <div class="detail-box">
            <div class="detail-header">
                <h3 id="licenceModalTitle"><?php echo htmlspecialchars(t('software.licences.modal_add')); ?></h3>
            </div>
            <div class="detail-body">
                <input type="hidden" id="licenceId" value="">

                <div class="form-group">
                    <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_application')); ?></label>
                    <select class="form-input" id="licenceAppId">
                        <option value=""><?php echo htmlspecialchars(t('software.licences.select_application')); ?></option>
                    </select>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="licenceType"><?php echo htmlspecialchars(t('software.licences.field_counted')); ?></label>
                        <?php /* How it is COUNTED. How long it lasts is the Term below - before 5.11.0
                                 "Subscription" was in this list, which left nowhere to say
                                 "per device AND perpetual". The values are stored as they are. */ ?>
                        <select class="form-input" id="licenceType">
                            <option value=""><?php echo htmlspecialchars(t('software.licences.select_type')); ?></option>
                            <option value="Per User"><?php echo htmlspecialchars(t('software.licences.type_per_user')); ?></option>
                            <option value="Per Device"><?php echo htmlspecialchars(t('software.licences.type_per_device')); ?></option>
                            <option value="Site"><?php echo htmlspecialchars(t('software.licences.type_site')); ?></option>
                            <option value="Concurrent"><?php echo htmlspecialchars(t('software.licences.type_concurrent')); ?></option>
                            <option value="Other"><?php echo htmlspecialchars(t('software.licences.type_other')); ?></option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_quantity')); ?></label>
                        <input type="number" class="form-input" id="licenceQuantity" min="0" placeholder="<?php echo htmlspecialchars(t('software.licences.quantity_placeholder')); ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="licenceTerm"><?php echo htmlspecialchars(t('software.licences.field_term')); ?></label>
                    <select class="form-input" id="licenceTerm" onchange="applyTerm()">
                        <option value=""><?php echo htmlspecialchars(t('software.licences.term_none')); ?></option>
                        <option value="subscription"><?php echo htmlspecialchars(t('software.licences.term_subscription')); ?></option>
                        <option value="perpetual"><?php echo htmlspecialchars(t('software.licences.term_perpetual')); ?></option>
                        <option value="perpetual_maintenance"><?php echo htmlspecialchars(t('software.licences.term_perpetual_maintenance')); ?></option>
                    </select>
                    <small class="field-hint"><?php echo htmlspecialchars(t('software.licences.term_hint')); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_key')); ?></label>
                    <input type="text" class="form-input" id="licenceKey" placeholder="<?php echo htmlspecialchars(t('software.licences.key_placeholder')); ?>">
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_cost')); ?></label>
                        <input type="number" class="form-input" id="licenceCost" step="0.01" min="0" placeholder="0.00">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_currency')); ?></label>
                        <?php /* Filled by Money.fill() - every currency, favourites first (GH #189). */ ?>
                        <select class="form-input" id="licenceCurrency"></select>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_purchase_date')); ?></label>
                        <input type="date" class="form-input" id="licencePurchaseDate">
                    </div>
                    <div class="form-group" id="licenceRenewalGroup">
                        <label class="form-label" id="licenceRenewalLabel" for="licenceRenewalDate"><?php echo htmlspecialchars(t('software.licences.field_renewal_date')); ?></label>
                        <input type="date" class="form-input" id="licenceRenewalDate">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group" id="licenceNoticeGroup">
                        <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_notice_days')); ?></label>
                        <input type="number" class="form-input" id="licenceNoticeDays" min="0" placeholder="<?php echo htmlspecialchars(t('software.licences.notice_placeholder')); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_status')); ?></label>
                        <select class="form-input" id="licenceStatus">
                            <option value="Active"><?php echo htmlspecialchars(t('software.licences.status_active')); ?></option>
                            <option value="Expired"><?php echo htmlspecialchars(t('software.licences.status_expired')); ?></option>
                            <option value="Cancelled"><?php echo htmlspecialchars(t('software.licences.status_cancelled')); ?></option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_portal_url')); ?></label>
                    <input type="url" class="form-input" id="licencePortalUrl" placeholder="https://...">
                </div>

                <?php /* GH #577: the contract it is bought under. Hidden until the list says the
                         analyst can open Contracts (and before Database Verification). */ ?>
                <div class="form-group" id="licenceContractGroup" style="display:none">
                    <label class="form-label" for="licenceContract"><?php echo htmlspecialchars(t('software.licences.field_contract')); ?></label>
                    <select class="form-input" id="licenceContract"></select>
                    <small style="color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('software.licences.contract_help')); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_vendor')); ?></label>
                    <input type="text" class="form-input" id="licenceVendorContact" placeholder="<?php echo htmlspecialchars(t('software.licences.vendor_placeholder')); ?>">
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo htmlspecialchars(t('software.licences.field_notes')); ?></label>
                    <textarea class="form-textarea" id="licenceNotes" rows="3" placeholder="<?php echo htmlspecialchars(t('software.licences.notes_placeholder')); ?>"></textarea>
                </div>
                <?php /* Attached documents (discussion #76) — the certificate, the
                         purchase order, the renewal quote. Hidden while ADDING:
                         an unsaved licence has no id to attach to. */ ?>
                <?php /* GH #437: who uses the seats - filled by loadSeats(). Hidden while ADDING. */ ?>
                <div id="licenceSeats" class="seats-panel" hidden></div>
                <div id="licenceDocuments" hidden></div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-danger" id="deleteLicenceBtn" onclick="deleteLicence()" style="display: none;"><?php echo htmlspecialchars(t('software.licences.delete')); ?></button>
                <div class="modal-footer-right">
                    <button class="btn btn-secondary" onclick="closeLicenceModal()"><?php echo htmlspecialchars(t('software.licences.cancel')); ?></button>
                    <button class="btn btn-primary" onclick="saveLicence()"><?php echo htmlspecialchars(t('software.licences.save')); ?></button>
                </div>
            </div>
        </div>
    </div>

    <script>
        const API_BASE = '../../api/software/';
        let allLicences = [];
        let licenceContracts = null;   // GH #577: null = the field is not offered
        let filteredLicences = [];
        let allApps = [];
        let searchTimeout = null;
        let sortColumn = 'app_name';
        let sortDirection = 'asc';

        document.addEventListener('DOMContentLoaded', function() {
            loadApps();
            loadLicences();
        });

        async function loadApps() {
            try {
                const response = await fetch(API_BASE + 'get_apps.php');
                const data = await response.json();
                if (data.success) {
                    allApps = data.apps;
                }
            } catch (error) {
                console.error('Error loading apps:', error);
            }
        }

        // Watchtower's Software card links here already filtered (discussion #388):
        // ?expiring=N (renewing within N days) or ?notice=N (notice period starts
        // within N days). The server applies the card's own conditions; this only
        // carries the number across and shows it as a chip.
        const watchFilter = (function () {
            const p = new URLSearchParams(location.search);
            for (const key of ['expiring', 'notice']) {
                const n = parseInt(p.get(key), 10);
                if (n >= 1 && n <= 366) return { key: key, days: n };
            }
            return null;
        })();
        let watchFilterOn = !!watchFilter;

        /** Draws the Watchtower filter chip, or nothing when the list is unfiltered. */
        function renderWatchFilterChip() {
            const box = document.getElementById('watchFilterChips');
            if (!box) return;
            if (!watchFilterOn) { box.innerHTML = ''; return; }
            const label = window.t('software.watch_filter.' + watchFilter.key, { days: watchFilter.days });
            box.innerHTML = '<button type="button" class="view-filter-chip" onclick="clearWatchFilter()" title="' + escapeHtml(window.t('software.watch_filter.remove')) + '" aria-label="' + escapeHtml(window.t('software.watch_filter.remove') + ': ' + label) + '">' + escapeHtml(label) + ' &#x2715;</button>';
        }

        /** Removes the Watchtower filter: back to the full list, and off the address so a reload stays unfiltered. */
        function clearWatchFilter() {
            watchFilterOn = false;
            try { const u = new URL(location.href); u.searchParams.delete(watchFilter.key); history.replaceState(null, '', u); } catch (e) { /* the list still clears */ }
            // Keep whatever is typed in the search box applied to the full list.
            loadLicences().then(() => { if (document.getElementById('licenceSearch').value.trim()) searchLicences(); });
        }

        /**
         * GH #577: fills the Contract dropdown - None, then the contracts this analyst can see.
         * A licence linked to a contract they cannot see keeps that link as "a contract you
         * cannot see", so saving the licence never quietly drops it.
         */
        function fillLicenceContract(licence) {
            const group = document.getElementById('licenceContractGroup');
            const sel = document.getElementById('licenceContract');
            if (!group || !sel) return;
            group.style.display = licenceContracts === null ? 'none' : '';
            if (licenceContracts === null) return;
            const cur = licence && licence.contract_id ? String(licence.contract_id) : '';
            let opts = '<option value="">' + escapeHtml(window.t('software.licences.contract_none')) + '</option>'
                + licenceContracts.map(c => '<option value="' + Number(c.id) + '">' + escapeHtml(c.label) + '</option>').join('');
            if (cur && !licenceContracts.some(c => String(c.id) === cur)) {
                opts += '<option value="' + Number(cur) + '">' + escapeHtml(window.t('software.licences.contract_hidden')) + '</option>';
            }
            sel.innerHTML = opts;
            sel.value = cur;
        }

        async function loadLicences() {
            try {
                renderWatchFilterChip();
                const response = await fetch(API_BASE + 'get_licences.php?with=contracts' + (watchFilterOn ? '&' + watchFilter.key + '=' + watchFilter.days : ''));
                const data = await response.json();
                if (data.success) {
                    allLicences = data.licences;
                    licenceContracts = Array.isArray(data.contracts) ? data.contracts : null;
                    filteredLicences = [...allLicences];
                    applySortAndRender();
                    // GH #437: ?licence=N (a person's page links here) opens that licence, once.
                    const want = parseInt(new URLSearchParams(location.search).get('licence'), 10);
                    if (want && !window.__licenceOpened && allLicences.some(l => Number(l.id) === want)) {
                        window.__licenceOpened = true;
                        openLicenceModal(want);
                    }
                } else {
                    document.getElementById('licenceTableBody').innerHTML =
                        '<tr><td colspan="7"><div class="empty-state">' + window.t('software.licences.load_error', { message: escapeHtml(data.error) }) + '</div></td></tr>';
                }
            } catch (error) {
                console.error('Error loading licences:', error);
                document.getElementById('licenceTableBody').innerHTML =
                    '<tr><td colspan="7"><div class="empty-state">' + window.t('software.licences.load_failed') + '</div></td></tr>';
            }
        }

        function searchLicences() {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => {
                const search = document.getElementById('licenceSearch').value.toLowerCase().trim();
                if (search === '') {
                    filteredLicences = [...allLicences];
                } else {
                    filteredLicences = allLicences.filter(l =>
                        (l.app_name || '').toLowerCase().includes(search) ||
                        (l.app_publisher || '').toLowerCase().includes(search) ||
                        licenceTypeText(l).toLowerCase().includes(search) ||
                        (l.licence_key || '').toLowerCase().includes(search) ||
                        (l.vendor_contact || '').toLowerCase().includes(search) ||
                        (l.notes || '').toLowerCase().includes(search)
                    );
                }
                applySortAndRender();
            }, 300);
        }

        function sortBy(column) {
            if (sortColumn === column) {
                sortDirection = sortDirection === 'asc' ? 'desc' : 'asc';
            } else {
                sortColumn = column;
                sortDirection = 'asc';
            }
            applySortAndRender();
        }

        function applySortAndRender() {
            filteredLicences.sort((a, b) => {
                let valA, valB;
                if (sortColumn === 'quantity' || sortColumn === 'cost') {
                    valA = parseFloat(a[sortColumn]) || 0;
                    valB = parseFloat(b[sortColumn]) || 0;
                } else {
                    valA = (a[sortColumn] || '').toString().toLowerCase();
                    valB = (b[sortColumn] || '').toString().toLowerCase();
                }
                if (valA < valB) return sortDirection === 'asc' ? -1 : 1;
                if (valA > valB) return sortDirection === 'asc' ? 1 : -1;
                return 0;
            });
            renderTable();
            updateSortIndicators();
        }

        function renderTable() {
            const tbody = document.getElementById('licenceTableBody');
            const countEl = document.getElementById('licenceCount');

            countEl.textContent = window.t(filteredLicences.length !== 1 ? 'software.licences.count_many' : 'software.licences.count_one', { count: filteredLicences.length });

            if (filteredLicences.length === 0) {
                tbody.innerHTML = `<tr><td colspan="7"><div class="empty-state">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"></path>
                    </svg>
                    ${window.t('software.licences.none')}
                </div></td></tr>`;
                return;
            }

            tbody.innerHTML = filteredLicences.map(l => {
                const renewalClass = getRenewalClass(l.renewal_date, l.notice_period_days);
                const statusClass = 'status-' + (l.status || 'active').toLowerCase();
                return `
                <tr onclick="openLicenceModal(${l.id})">
                    <td>
                        ${escapeHtml(l.app_name)}
                        ${l.app_publisher ? '<div class="publisher-text">' + escapeHtml(l.app_publisher) + '</div>' : ''}
                    </td>
                    <td>${l.licence_type
                            ? '<span class="type-badge">' + escapeHtml(countedLabel(l.licence_type)) + '</span>'
                            : '<span class="type-unset">' + escapeHtml(window.t('software.licences.type_not_set')) + '</span>'}${l.licence_term
                            ? '<span class="term-badge">' + escapeHtml(window.t('software.licences.term_' + l.licence_term)) + '</span>' : ''}</td>
                    <td>${l.quantity != null ? escapeHtml(String(l.quantity)) : '\u2014'}</td>
                    <td>${seatsCell(l)}</td>
                    <td class="${renewalClass}">${l.renewal_date ? formatDate(l.renewal_date)
                        : (l.licence_term === 'perpetual' ? '<span class="no-renewal">' + escapeHtml(window.t('software.licences.no_renewal')) + '</span>' : '\u2014')}</td>
                    <td><span class="${statusClass}">${escapeHtml(l.status)}</span></td>
                    <td class="cost-text">${formatCost(l.cost, l.currency)}</td>
                </tr>`;
            }).join('');
        }

        // How a licence is counted, in the analyst's language. Stored as the English
        // words; a value typed in through the API that the form does not offer is shown as it is.
        const COUNTED = { 'Per User': 'type_per_user', 'Per Device': 'type_per_device', 'Site': 'type_site',
                          'Concurrent': 'type_concurrent', 'Other': 'type_other' };
        function countedLabel(type) {
            return COUNTED[type] ? window.t('software.licences.' + COUNTED[type]) : type;
        }
        /** "Per device · Perpetual" - for the search box and the CSV. */
        function licenceTypeText(l) {
            return [l.licence_type ? countedLabel(l.licence_type) : '',
                    l.licence_term ? window.t('software.licences.term_' + l.licence_term) : ''].filter(Boolean).join(' · ');
        }
        /** A perpetual licence never renews: no renewal date, no notice period. With
         *  maintenance (Software Assurance, say) the date is when the maintenance renews. */
        function applyTerm() {
            const term = document.getElementById('licenceTerm').value;
            document.getElementById('licenceRenewalGroup').hidden = term === 'perpetual';
            document.getElementById('licenceNoticeGroup').hidden = term === 'perpetual';
            document.getElementById('licenceRenewalLabel').textContent = window.t(term === 'perpetual_maintenance'
                ? 'software.licences.field_maintenance_date' : 'software.licences.field_renewal_date');
        }

        function getRenewalClass(renewalDate, noticeDays) {
            if (!renewalDate) return '';
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            const renewal = new Date(renewalDate + 'T00:00:00');
            if (renewal < today) return 'renewal-overdue';
            const notice = noticeDays || 30;
            const warningDate = new Date(renewal);
            warningDate.setDate(warningDate.getDate() - notice);
            if (today >= warningDate) return 'renewal-warning';
            return 'renewal-ok';
        }

        /** A licence cost in the viewer's format (System -> Currencies, GH #189); a dash when there is none. */
        function formatCost(cost, currency) {
            if (cost == null || cost === '') return '\u2014';
            return Money.format(cost, currency);
        }

        function formatDate(dateStr) {
            if (!dateStr) return '';
            const d = new Date(dateStr + 'T00:00:00');
            if (isNaN(d)) return dateStr;
            return fmtNaiveDate(d);
        }

        function openLicenceModal(licenceId) {
            // Reset form
            document.getElementById('licenceId').value = '';
            document.getElementById('licenceAppId').value = '';
            document.getElementById('licenceType').value = '';
            document.getElementById('licenceTerm').value = '';
            document.getElementById('licenceQuantity').value = '';
            document.getElementById('licenceKey').value = '';
            document.getElementById('licenceCost').value = '';
            Money.fill(document.getElementById('licenceCurrency'), Money.def());
            document.getElementById('licencePurchaseDate').value = '';
            document.getElementById('licenceRenewalDate').value = '';
            document.getElementById('licenceNoticeDays').value = '';
            document.getElementById('licenceStatus').value = 'Active';
            document.getElementById('licencePortalUrl').value = '';
            document.getElementById('licenceVendorContact').value = '';
            document.getElementById('licenceNotes').value = '';
            fillLicenceContract(null);   // GH #577
            document.getElementById('deleteLicenceBtn').style.display = 'none';

            // Populate app dropdown
            const appSelect = document.getElementById('licenceAppId');
            appSelect.innerHTML = '<option value="">' + window.t('software.licences.select_application') + '</option>';
            allApps.forEach(app => {
                const opt = document.createElement('option');
                opt.value = app.id;
                opt.textContent = app.display_name + (app.publisher ? ' (' + app.publisher + ')' : '');
                appSelect.appendChild(opt);
            });

            if (licenceId) {
                // Edit mode
                document.getElementById('licenceModalTitle').textContent = window.t('software.licences.modal_edit');
                const licence = allLicences.find(l => l.id == licenceId);
                if (licence) {
                    document.getElementById('licenceId').value = licence.id;
                    document.getElementById('licenceAppId').value = licence.app_id;
                    document.getElementById('licenceType').value = licence.licence_type;
                    document.getElementById('licenceTerm').value = licence.licence_term || '';
                    document.getElementById('licenceQuantity').value = licence.quantity != null ? licence.quantity : '';
                    document.getElementById('licenceKey').value = licence.licence_key || '';
                    document.getElementById('licenceCost').value = licence.cost != null ? licence.cost : '';
                    Money.fill(document.getElementById('licenceCurrency'), licence.currency || Money.def());
                    document.getElementById('licencePurchaseDate').value = licence.purchase_date || '';
                    document.getElementById('licenceRenewalDate').value = licence.renewal_date || '';
                    document.getElementById('licenceNoticeDays').value = licence.notice_period_days != null ? licence.notice_period_days : '';
                    document.getElementById('licenceStatus').value = licence.status || 'Active';
                    document.getElementById('licencePortalUrl').value = licence.portal_url || '';
                    document.getElementById('licenceVendorContact').value = licence.vendor_contact || '';
                    document.getElementById('licenceNotes').value = licence.notes || '';
                    fillLicenceContract(licence);   // GH #577
                    document.getElementById('deleteLicenceBtn').style.display = 'inline-flex';
                }
            } else {
                document.getElementById('licenceModalTitle').textContent = window.t('software.licences.modal_add_caps');
            }

            // Attached documents (discussion #76). Only for a licence that exists —
            // adding a new one has no id to attach to yet.
            const licDocs = document.getElementById('licenceDocuments');
            if (licDocs) {
                if (licenceId && window.FreeITSMDocuments) {
                    licDocs.hidden = false;
                    FreeITSMDocuments.mount(licDocs, {
                        parentType: 'software_licence',
                        parentId:   licenceId,
                        apiBase:    '../../api/documents/',
                        showHeading: true
                    });
                } else {
                    licDocs.hidden = true;
                    licDocs.innerHTML = '';
                }
            }

            // GH #437: the seats, for a licence that exists.
            const seatsBox = document.getElementById('licenceSeats');
            seatsBox.hidden = !licenceId;
            seatsBox.innerHTML = '';
            if (licenceId) loadSeats(licenceId);

            applyTerm();
            document.getElementById('licenceOverlay').classList.add('open');
        }

        // ── Seats (GH #437) ─────────────────────────────────────────────
        // "22 of 25 used", who has them, and giving or taking one back. Over the quantity is
        // allowed and shown in red - the rules are in includes/services/software_seats.php.
        const SW_READ_ONLY = <?php echo $swReadOnly ? 'true' : 'false'; ?>;
        const SW_BASE = <?php echo json_encode(BASE_URL); ?>;
        let seatState = null, seatSearchTimer = null;

        function seatsCell(l) {
            if (l.seats_used === null || l.seats_used === undefined) return '\u2014';
            const n = Number(l.seats_used);
            if (l.quantity == null) return escapeHtml(String(n));
            const over = n > Number(l.quantity);
            return `<span class="${over ? 'seats-over' : ''}">${escapeHtml(window.t('software.seats.used_of', { used: n, total: l.quantity }))}</span>`;
        }

        async function loadSeats(licenceId) {
            const box = document.getElementById('licenceSeats');
            try {
                const d = await fetch(API_BASE + 'licence_seats.php?licence_id=' + encodeURIComponent(licenceId)).then(r => r.json());
                if (!d.success) { box.innerHTML = `<p class="seats-note">${escapeHtml(d.error || window.t('software.seats.load_failed'))}</p>`; return; }
                seatState = d;
                renderSeats();
            } catch (e) { box.innerHTML = `<p class="seats-note">${escapeHtml(window.t('software.seats.load_failed'))}</p>`; }
        }

        function renderSeats() {
            const box = document.getElementById('licenceSeats');
            const L = seatState.licence, T = (k, p) => window.t('software.seats.' + k, p);
            const count = L.quantity != null ? T('used_of', { used: L.used, total: L.quantity }) : T('used_n', { used: L.used });
            const kinds = L.takes;
            const row = s => `
                <div class="seat-row">
                    <span class="seat-kind">${escapeHtml(T('kind_' + s.kind))}</span>
                    <span class="seat-name">${s.name === null ? `<em>${escapeHtml(T('other_company'))}</em>`
                        : (s.url ? `<a href="${escapeHtml(SW_BASE + s.url)}" target="_blank" rel="noopener">${escapeHtml(s.name || '#')}</a>` : escapeHtml(s.name))}
                        ${s.detail ? `<span class="seat-detail">${escapeHtml(s.detail)}</span>` : ''}
                        ${s.note ? `<span class="seat-detail">${escapeHtml(s.note)}</span>` : ''}</span>
                    <span class="seat-since">${escapeHtml(s.removed ? T('removed_on', { date: formatDate(String(s.removed).slice(0, 10)), who: s.removed_by || (s.from_group !== null ? T('by_sync') : '-') })
                                                                     : T('since', { date: formatDate(String(s.assigned).slice(0, 10)) }))}
                        ${s.from_group !== null && s.from_group !== undefined ? `<span class="seat-detail">${escapeHtml(T('from_group', { name: s.from_group || '?' }))}</span>` : ''}</span>
                    ${!s.removed && !SW_READ_ONLY && s.name !== null && (s.from_group === null || s.from_group === undefined) ? `<button type="button" class="btn btn-secondary btn-sm" onclick="removeSeat(${s.id})">${escapeHtml(T('remove'))}</button>` : ''}
                </div>`;
            box.innerHTML = `
                <div class="seats-head">
                    <span class="form-label">${escapeHtml(T('heading'))}</span>
                    <span class="seats-count ${L.over ? 'seats-over' : ''}">${escapeHtml(count)}</span>
                </div>
                ${L.over ? `<p class="seats-warn">${escapeHtml(T('over', { over: L.used - L.quantity }))}</p>` : ''}
                ${seatState.seats.length ? seatState.seats.map(row).join('') : `<p class="seats-note">${escapeHtml(T('none_' + (kinds.length > 1 ? 'either' : kinds[0])))}</p>`}
                ${SW_READ_ONLY ? '' : `
                <div class="seat-add">
                    <select id="seatKind" class="form-input" onchange="searchSeat()"${kinds.length > 1 ? '' : ' hidden'}>
                        ${kinds.map(k => `<option value="${escapeHtml(k)}">${escapeHtml(T('kind_' + k))}</option>`).join('')}</select>
                    <div class="seat-search">
                        <input type="text" id="seatSearch" class="form-input" autocomplete="off" oninput="searchSeat()"
                               placeholder="${escapeHtml(T(kinds.length > 1 ? 'search_either' : 'search_' + kinds[0]))}">
                        <div class="seat-results" id="seatResults"></div>
                    </div>
                </div>`}
                ${groupsHtml(L)}
                ${seatState.history.length ? `<details class="seat-history"><summary>${escapeHtml(T('history', { n: seatState.history.length }))}</summary>
                    ${seatState.history.map(row).join('')}</details>` : ''}`;
        }

        // GH #578: the directory groups that fill this licence - people only, kept in step by the directory import.
        let groupSearchTimer = null;
        function groupsHtml(L) {
            const T = (k, p) => window.t('software.seats.' + k, p);
            if (!seatState.groups_ready) return '';
            if (!L.takes.includes('person')) return `<p class="seats-note">${escapeHtml(T('groups_per_device'))}</p>`;
            const groups = seatState.groups || [];
            const over = L.quantity != null && seatState.group_members > Number(L.quantity);
            return `<div class="seat-groups">
                <div class="seats-head"><span class="form-label">${escapeHtml(T('groups_heading'))}</span></div>
                ${groups.length ? groups.map(g => `<div class="seat-row">
                    <span class="seat-name">${escapeHtml(g.name)}<span class="seat-detail">${escapeHtml(g.active ? T('group_members', { n: g.members }) : T('group_gone'))}</span></span>
                    ${SW_READ_ONLY ? '' : `<button type="button" class="btn btn-secondary btn-sm" onclick="removeSeatGroup(${Number(g.id)})">${escapeHtml(T('remove'))}</button>`}
                </div>`).join('') : `<p class="seats-note">${escapeHtml(T('groups_none'))}</p>`}
                ${over ? `<p class="seats-warn">${escapeHtml(T('group_over', { n: seatState.group_members, q: L.quantity }))}</p>` : ''}
                ${SW_READ_ONLY ? '' : `<div class="seat-add"><div class="seat-search">
                    <input type="text" id="groupSearch" class="form-input" autocomplete="off" oninput="searchSeatGroup()" placeholder="${escapeHtml(T('group_search'))}">
                    <div class="seat-results" id="groupResults"></div></div></div>`}
                <p class="seats-note">${escapeHtml(T('groups_hint'))}</p>
            </div>`;
        }
        function searchSeatGroup() {
            clearTimeout(groupSearchTimer);
            const q = document.getElementById('groupSearch').value.trim();
            const res = document.getElementById('groupResults');
            if (q.length < 2) { res.classList.remove('open'); return; }
            groupSearchTimer = setTimeout(async () => {
                try {
                    const d = await fetch(API_BASE + 'licence_seats.php?search=group&q=' + encodeURIComponent(q)).then(r => r.json());
                    const rows = (d.success && d.results) || [];
                    res.innerHTML = rows.length ? rows.map(r => `<div class="seat-result" onclick="addSeatGroup(${Number(r.id)})">
                            <strong>${escapeHtml(r.name)}</strong> <span class="seat-detail">${escapeHtml(window.t('software.seats.group_members', { n: r.members }))}</span></div>`).join('')
                        : `<div class="seat-result seat-none">${escapeHtml(window.t('software.seats.search_none'))}</div>`;
                    res.classList.add('open');
                } catch (e) { res.classList.remove('open'); }
            }, 300);
        }
        async function addSeatGroup(groupId) {
            const id = seatState.licence.id;
            const d = await seatPost({ action: 'add_group', licence_id: id, group_id: groupId });
            if (!d) return;
            showToast(window.t('software.seats.group_added', { added: d.added }), 'success');
            await loadSeats(id);
            refreshSeatCount(id);
        }
        async function removeSeatGroup(groupId) {
            const id = seatState.licence.id;
            const d = await seatPost({ action: 'remove_group', licence_id: id, group_id: groupId });
            if (!d) return;
            showToast(window.t('software.seats.group_removed', { removed: d.removed }), 'success');
            await loadSeats(id);
            refreshSeatCount(id);
        }

        function searchSeat() {
            clearTimeout(seatSearchTimer);
            const q = document.getElementById('seatSearch').value.trim();
            const kind = document.getElementById('seatKind').value;
            const res = document.getElementById('seatResults');
            if (q.length < 2) { res.classList.remove('open'); return; }
            seatSearchTimer = setTimeout(async () => {
                try {
                    const d = await fetch(API_BASE + 'licence_seats.php?search=' + kind + '&q=' + encodeURIComponent(q)).then(r => r.json());
                    const rows = (d.success && d.results) || [];
                    res.innerHTML = rows.length ? rows.map(r => `<div class="seat-result" onclick="assignSeat('${kind}', ${Number(r.id)})">
                            <strong>${escapeHtml(r.name)}</strong>${r.detail ? ` <span class="seat-detail">${escapeHtml(r.detail)}</span>` : ''}</div>`).join('')
                        : `<div class="seat-result seat-none">${escapeHtml(window.t('software.seats.search_none'))}</div>`;
                    res.classList.add('open');
                } catch (e) { res.classList.remove('open'); }
            }, 300);
        }

        async function seatPost(body) {
            const d = await fetch(API_BASE + 'licence_seats.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
                .then(r => r.json()).catch(() => ({ success: false }));
            if (!d.success) { showToast(d.error || window.t('software.seats.save_failed'), 'error'); return null; }
            return d;
        }

        async function assignSeat(kind, holderId) {
            const id = seatState.licence.id;
            const d = await seatPost({ action: 'assign', licence_id: id, kind, holder_id: holderId });
            if (!d) return;
            showToast(window.t(d.over ? 'software.seats.assigned_over' : 'software.seats.assigned'), d.over ? 'warning' : 'success');
            await loadSeats(id);
            refreshSeatCount(id);
        }

        async function removeSeat(seatId) {
            const id = seatState.licence.id;
            if (!(await seatPost({ action: 'remove', seat_id: seatId }))) return;
            showToast(window.t('software.seats.removed'), 'success');
            await loadSeats(id);
            refreshSeatCount(id);
        }

        // The table's "Used" for this licence, without reloading the list.
        function refreshSeatCount(id) {
            const l = allLicences.find(x => Number(x.id) === Number(id));
            if (l && seatState) { l.seats_used = seatState.licence.used; renderTable(); }
        }

        function closeLicenceModal() {
            document.getElementById('licenceOverlay').classList.remove('open');
        }

        async function saveLicence() {
            const appId = document.getElementById('licenceAppId').value;
            const licenceType = document.getElementById('licenceType').value;

            if (!appId) {
                showToast(window.t('software.licences.select_app_warn'), 'error');
                return;
            }
            if (!licenceType) {
                showToast(window.t('software.licences.select_type_warn'), 'error');
                return;
            }

            const payload = {
                id: document.getElementById('licenceId').value || null,
                app_id: parseInt(appId),
                licence_type: licenceType,
                licence_term: document.getElementById('licenceTerm').value || null,
                licence_key: document.getElementById('licenceKey').value,
                quantity: document.getElementById('licenceQuantity').value,
                cost: document.getElementById('licenceCost').value,
                currency: document.getElementById('licenceCurrency').value,
                purchase_date: document.getElementById('licencePurchaseDate').value,
                // Perpetual: the fields are hidden and nothing renews (the server clears them too).
                renewal_date: document.getElementById('licenceTerm').value === 'perpetual' ? '' : document.getElementById('licenceRenewalDate').value,
                notice_period_days: document.getElementById('licenceTerm').value === 'perpetual' ? '' : document.getElementById('licenceNoticeDays').value,
                status: document.getElementById('licenceStatus').value,
                portal_url: document.getElementById('licencePortalUrl').value,
                vendor_contact: document.getElementById('licenceVendorContact').value,
                notes: document.getElementById('licenceNotes').value
            };
            // GH #577: only sent when the field was offered - left out, the server keeps the link.
            if (licenceContracts !== null) payload.contract_id = document.getElementById('licenceContract').value || null;

            try {
                const response = await fetch(API_BASE + 'save_licence.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await response.json();
                if (data.success) {
                    closeLicenceModal();
                    loadLicences();
                } else {
                    showToast(window.t('software.licences.save_error', { message: data.error }), 'error');
                }
            } catch (error) {
                console.error('Error saving licence:', error);
                showToast(window.t('software.licences.save_failed'), 'error');
            }
        }

        async function deleteLicence() {
            const id = document.getElementById('licenceId').value;
            if (!id) return;
            if (!(await showConfirm({ title: window.t('software.licences.delete_confirm_title'), message: window.t('software.licences.delete_confirm'), okLabel: window.t('software.licences.delete_ok'), okClass: 'danger' }))) return;

            try {
                const response = await fetch(API_BASE + 'delete_licence.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: parseInt(id) })
                });
                const data = await response.json();
                if (data.success) {
                    closeLicenceModal();
                    loadLicences();
                } else {
                    showToast(window.t('software.licences.delete_error', { message: data.error }), 'error');
                }
            } catch (error) {
                console.error('Error deleting licence:', error);
                showToast(window.t('software.licences.delete_failed'), 'error');
            }
        }

        function exportLicencesCSV() {
            if (!filteredLicences.length) return;

            const headers = [
                window.t('software.licences.csv_application'),
                window.t('software.licences.csv_publisher'),
                window.t('software.licences.csv_type'),
                window.t('software.licences.field_term'),
                window.t('software.licences.csv_quantity'),
                window.t('software.licences.csv_key'),
                window.t('software.licences.csv_renewal'),
                window.t('software.licences.csv_notice'),
                window.t('software.licences.csv_status'),
                window.t('software.licences.csv_cost'),
                window.t('software.licences.csv_currency'),
                window.t('software.licences.csv_purchase'),
                window.t('software.licences.csv_portal'),
                window.t('software.licences.csv_vendor'),
                window.t('software.licences.csv_notes')
            ];
            const rows = [headers.map(h => csvCell(h)).join(',')];

            filteredLicences.forEach(l => {
                rows.push([
                    csvCell(l.app_name || ''),
                    csvCell(l.app_publisher || ''),
                    csvCell(l.licence_type ? countedLabel(l.licence_type) : ''),
                    csvCell(l.licence_term ? window.t('software.licences.term_' + l.licence_term) : ''),
                    csvCell(l.quantity != null ? String(l.quantity) : ''),
                    csvCell(l.licence_key || ''),
                    csvCell(l.renewal_date || ''),
                    csvCell(l.notice_period_days != null ? String(l.notice_period_days) : ''),
                    csvCell(l.status || ''),
                    csvCell(l.cost != null ? String(l.cost) : ''),
                    csvCell(l.currency || ''),
                    csvCell(l.purchase_date || ''),
                    csvCell(l.portal_url || ''),
                    csvCell(l.vendor_contact || ''),
                    csvCell(l.notes || '')
                ].join(','));
            });

            const csv = '\uFEFF' + rows.join('\r\n');
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = window.t('software.licences.csv_filename') + '.csv';
            a.click();
            URL.revokeObjectURL(url);
        }

        function csvCell(text) {
            text = String(text);
            if (text.includes(',') || text.includes('"') || text.includes('\n')) {
                return '"' + text.replace(/"/g, '""') + '"';
            }
            return text;
        }

        function updateSortIndicators() {
            const columns = {
                'app_name': 'thApp',
                'licence_type': 'thType',
                'quantity': 'thQty',
                'seats_used': 'thUsed',   // GH #437
                'renewal_date': 'thRenewal',
                'status': 'thStatus',
                'cost': 'thCost'
            };

            Object.entries(columns).forEach(([col, id]) => {
                const th = document.getElementById(id);
                const icon = th.querySelector('.sort-icon');
                if (col === sortColumn) {
                    th.classList.add('sort-active');
                    icon.textContent = sortDirection === 'asc' ? '\u25B2' : '\u25BC';
                } else {
                    th.classList.remove('sort-active');
                    icon.textContent = '';
                }
            });
        }

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeLicenceModal();
        });
    </script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
