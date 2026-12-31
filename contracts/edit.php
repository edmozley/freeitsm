<?php
/**
 * Contracts Module - Add/Edit Contract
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
$contract_id = $_GET['id'] ?? null;
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('contracts', $contract_id ? t('contracts.edit.page_title_edit') : t('contracts.edit.page_title_add'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <script src="../assets/js/tinymce/tinymce.min.js?v=8.10.2"></script>
    <style>
        /* Full-screen layout with sidebar - matches contracts dashboard */
        body { --accent: var(--con-accent, #f59e0b); }
        .contracts-layout {
            display: flex;
            height: calc(100vh - 48px);
            background: var(--app-bg, #f5f5f5);
        }
        .contracts-sidebar {
            width: 260px;
            background: var(--surface, white);
            border-right: 1px solid var(--border, #ddd);
            padding: var(--space-5, 20px);
            overflow-y: auto;
            flex-shrink: 0;
        }
        .contracts-main {
            flex: 1;
            overflow-y: auto;
            padding: 30px 30px 0 30px;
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
            background: #f59e0b; color: white;
            border: none; border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px); font-weight: 500;
            cursor: pointer; transition: background 0.2s;
            text-align: center; text-decoration: none;
            box-sizing: border-box;
        }
        .sidebar-add-btn:hover { background: #d97706; }

        .form-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-xl, 10px);
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            overflow: hidden;
        }

        .form-card-header {
            padding: var(--space-5, 20px) 30px;
            border-bottom: 1px solid var(--border-soft, #eee);
        }

        .form-card-header h2 { margin: 0; font-size: var(--font-size-3xl, 20px); color: var(--text, #333); }

        .form-card-body { padding: 30px; }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: var(--space-5, 20px);
            margin-bottom: var(--space-5, 20px);
        }

        .form-group { margin-bottom: var(--space-5, 20px); }
        .form-group label { display: block; margin-bottom: 6px; font-weight: 500; font-size: var(--font-size-md, 13px); color: var(--text, #333); }

        .form-group input, .form-group select, .form-group textarea {
            width: 100%; padding: 10px var(--space-3, 12px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px); box-sizing: border-box; font-family: inherit;
            transition: border-color 0.15s, box-shadow 0.15s;
        }

        .form-group textarea { height: 80px; resize: vertical; }
        /* GH #570: the notice period's number and unit side by side; the worked-out date. */
        .notice-pair { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-2, 8px); }
        .notice-calc { padding: var(--space-2, 8px) var(--space-3, 12px); background: var(--surface-2, #f7f7f9); border-radius: var(--radius-sm, 4px); margin-bottom: var(--space-2, 8px); }
        .notice-muted { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); }
        .notice-warn { color: var(--warning-text, #b45309); font-size: var(--font-size-sm, 12px); }
        .form-group .lbl { display: block; margin-bottom: var(--space-2, 8px); font-weight: 500; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .form-group label.notice-tick { display: flex; align-items: center; gap: var(--space-2, 8px); font-weight: 400; }
        .form-group label.notice-tick input { width: auto; }

        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none; border-color: var(--con-accent, #f59e0b); box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.1);
        }

        .form-section {
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text-dim, #888);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: var(--space-3, 12px) 0 6px 0;
            margin-top: 10px;
            border-top: 1px solid var(--border-soft, #eee);
        }

        .form-hint { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); margin-top: var(--space-1, 4px); }

        .form-actions {
            position: sticky;
            bottom: 0;
            background: var(--surface, #fff);
            border-top: 1px solid var(--border, #ddd);
            box-shadow: 0 -2px 6px rgba(0,0,0,0.04);
            padding: 10px var(--space-4, 16px) 22px var(--space-4, 16px);
            margin: var(--space-4, 16px) -30px 0 -30px;
            display: flex;
            align-items: center;
            gap: var(--space-3, 12px);
            z-index: 10;
        }

        .btn { padding: 10px var(--space-5, 20px); border: none; border-radius: var(--radius-sm, 4px); cursor: pointer; font-size: var(--font-size-lg, 14px); font-weight: 500; transition: all 0.2s; text-decoration: none; }
        .btn-primary { background-color: #f59e0b; color: white; }
        .btn-primary:hover { background-color: #d97706; }
        .btn-secondary { background: var(--surface-3, #e0e0e0); color: var(--text, #333); }
        .btn-secondary:hover { background: var(--surface-hover, #d0d0d0); }


        .toggle-switch { position: relative; display: inline-block; width: 44px; height: 24px; flex-shrink: 0; }
        .toggle-switch input { opacity: 0; width: 0; height: 0; }
        /* 🔴 The OFF track was `var(--surface-3)`, which is a SURFACE token —
           `#f8f8f8` light, `#20242b` dark. In dark mode that is all but the
           panel colour behind it, so the track vanished and the only thing
           left was the white knob: two white dots that did not read as
           controls at all until you tapped one.

           ⭐ Every other toggle in the product uses a flat `#ccc` here
           (inbox.css:2822, knowledge.css:1220) precisely because a control's
           track must NOT follow the surface it sits on — it has to contrast
           with it in both themes, which is the one thing a surface token
           guarantees it will not do. This was the only place that reached for
           one. Restoring the canonical value fixes dark mode outright and
           makes the switch look like every other switch in FreeITSM.

           ⚠️ THIS ONE IS DELIBERATELY NOT GATED TO MOBILE, and it is the only
           change in the polish round that alters the desktop render. It is a
           reported bug rather than mobile work: the track was `#f8f8f8` on a
           white panel in LIGHT mode too, so the switch was near-invisible at
           every width and in both themes — it simply showed up first in dark.
           Gating it would have left the desktop screen carrying the fault Ed
           had just asked to have fixed. The visible desktop change is that an
           OFF switch's track goes from near-white to the same grey every other
           switch in the product already uses. Flagged rather than slipped in. */
        .toggle-slider {
            position: absolute; cursor: pointer;
            top: 0; left: 0; right: 0; bottom: 0;
            background: #ccc; border-radius: 24px; transition: background 0.2s;
        }
        .toggle-slider::before {
            content: ''; position: absolute;
            height: 18px; width: 18px; left: 3px; bottom: 3px;
            background: white; border-radius: 50%; transition: transform 0.2s;
        }
        .toggle-switch input:checked + .toggle-slider { background: var(--con-accent, #f59e0b); }
        .toggle-switch input:checked + .toggle-slider::before { transform: translateX(20px); }
        .toggle-row { display: flex; align-items: center; gap: 10px; font-size: var(--font-size-lg, 14px); cursor: pointer; margin-bottom: 15px; }

        .terms-tabs { display: flex; gap: 0; border-bottom: 2px solid var(--border, #e0e0e0); margin-bottom: 0; }
        .terms-tab {
            padding: 10px var(--space-5, 20px); font-size: var(--font-size-md, 13px); font-weight: 500; color: var(--text-muted, #666); cursor: pointer;
            background: none; border: none; border-bottom: 2px solid transparent; margin-bottom: -2px; transition: all 0.15s;
        }
        .terms-tab:hover { color: var(--text, #333); background: var(--surface-hover, #f5f5f5); }
        .terms-tab.active { color: var(--con-accent, #f59e0b); border-bottom-color: var(--con-accent, #f59e0b); font-weight: 600; }
        .terms-panel { display: none; padding-top: var(--space-4, 16px); }
        .terms-panel.active { display: block; }
        .terms-empty { color: var(--text-dim, #999); font-size: var(--font-size-md, 13px); padding: var(--space-3, 12px) 0; }
        .terms-empty a { color: var(--con-accent, #f59e0b); }

        [data-theme-mode="dark"] .sidebar-link:hover { background: #3a2e12; }
        /* Supplier / Customer (#153) */
        .party-label { display: block; margin-bottom: 6px; font-weight: 500; color: var(--text, #333); font-size: var(--font-size-lg, 14px); }
        .party-switch { display: inline-flex; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); overflow: hidden; margin-bottom: var(--space-2, 8px); }
        .party-switch label { display: flex; align-items: center; gap: 6px; padding: 6px 14px; cursor: pointer; font-size: var(--font-size-md, 13px); color: var(--text, #333); margin: 0; }
        .party-switch label:first-child { border-right: 1px solid var(--border, #ddd); }
        .party-switch label:has(input:checked) { background: var(--con-accent-soft, #fef3c7); color: var(--text, #222); font-weight: 600; }
        #partyCustomer > select { margin-bottom: var(--space-2, 8px); }
        .person-picker { position: relative; }
        .person-picker input[type=text] { width: 100%; box-sizing: border-box; padding-right: 30px; }
        .person-clear { position: absolute; right: 6px; top: 50%; transform: translateY(-50%); border: none; background: none; font-size: var(--font-size-2xl, 18px); color: var(--text-muted, #777); cursor: pointer; line-height: 1; }
        .person-results { position: absolute; z-index: 20; left: 0; right: 0; top: 100%; margin: 2px 0 0; padding: var(--space-1, 4px); list-style: none; background: var(--surface, #fff); border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); box-shadow: 0 6px 18px rgba(0,0,0,.12); max-height: 240px; overflow-y: auto; }
        .person-results li { padding: 6px var(--space-2, 8px); border-radius: var(--radius-sm, 4px); cursor: pointer; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .person-results li small { display: block; color: var(--text-muted, #777); font-size: var(--font-size-sm, 12px); }
        .person-results li[aria-selected="true"], .person-results li:hover { background: var(--surface-hover, #f3f4f6); }
        .party-hint { display: block; margin-top: 6px; color: var(--text-muted, #777); font-size: var(--font-size-sm, 12px); }
    </style>
    <!-- Mobile layer: linked AFTER this page's own <style> so its @media rules win on ties. -->
    <link rel="stylesheet" href="../assets/css/contract-dp.css?v=2">
    <link rel="stylesheet" href="../assets/css/info-tip.css?v=3">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="contracts" data-mobile-page="contract-edit">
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
        </div>

        <!-- Main Content -->
        <div class="contracts-main">
        <div class="form-card">
            <div class="form-card-header">
                <h2 id="pageTitle"><?php echo htmlspecialchars($contract_id ? t('contracts.edit.heading_edit') : t('contracts.edit.heading_add')); ?></h2>
            </div>
            <div class="form-card-body">
                <form id="contractForm" autocomplete="off">
                    <!-- The company the contract BELONGS to (3.5.0) - who can see it. Hidden
                         on a single-company install; who it is WITH is set further down. -->
                    <div class="form-group" id="ownerCompanyGroup" hidden>
                        <label for="ownerTenantId"><?php echo htmlspecialchars(t('contracts.edit.company')); ?> *</label>
                        <select id="ownerTenantId"></select>
                        <small class="party-hint"><?php echo htmlspecialchars(t('contracts.edit.company_hint')); ?></small>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="contractNumber"><?php echo htmlspecialchars(t('contracts.edit.contract_number')); ?> *</label>
                            <input type="text" id="contractNumber" required placeholder="<?php echo htmlspecialchars(t('contracts.edit.contract_number_ph')); ?>">
                        </div>
                        <div class="form-group">
                            <label for="contractStatusId"><?php echo htmlspecialchars(t('contracts.detail.status')); ?></label>
                            <select id="contractStatusId">
                                <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.none')); ?> --</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="title"><?php echo htmlspecialchars(t('contracts.detail.title_label')); ?> *</label>
                        <input type="text" id="title" required placeholder="<?php echo htmlspecialchars(t('contracts.edit.title_ph')); ?>">
                    </div>

                    <div class="form-group">
                        <label for="description"><?php echo htmlspecialchars(t('contracts.detail.description')); ?></label>
                        <textarea id="description" placeholder="<?php echo htmlspecialchars(t('contracts.edit.description_ph')); ?>"></textarea>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <!-- Who the contract is WITH (#153): a supplier (we buy) or a customer (we sell). -->
                            <span class="party-label"><?php echo htmlspecialchars(t('contracts.party.with')); ?></span>
                            <div class="party-switch" role="radiogroup" aria-label="<?php echo htmlspecialchars(t('contracts.party.with')); ?>">
                                <label><input type="radio" name="partyType" value="supplier" checked onchange="showParty()"> <?php echo htmlspecialchars(t('contracts.party.supplier')); ?></label>
                                <label><input type="radio" name="partyType" value="customer" onchange="showParty()"> <?php echo htmlspecialchars(t('contracts.party.customer')); ?></label>
                            </div>
                            <div id="partySupplier">
                                <select id="supplierId" aria-label="<?php echo htmlspecialchars(t('contracts.detail.supplier')); ?>">
                                    <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.select_supplier')); ?> --</option>
                                </select>
                            </div>
                            <div id="partyCustomer" hidden>
                                <select id="customerTenantId" aria-label="<?php echo htmlspecialchars(t('contracts.party.company')); ?>" onchange="clearPersonIfOtherCompany()" hidden>
                                    <option value="">-- <?php echo htmlspecialchars(t('contracts.party.select_company')); ?> --</option>
                                </select>
                                <div class="person-picker">
                                    <input type="text" id="customerPersonSearch" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('contracts.party.person_ph')); ?>" aria-label="<?php echo htmlspecialchars(t('contracts.party.person')); ?>" oninput="searchPeople()" onkeydown="personKeys(event)">
                                    <input type="hidden" id="customerUserId">
                                    <button type="button" class="person-clear" id="customerPersonClear" onclick="clearPerson()" title="<?php echo htmlspecialchars(t('contracts.party.clear_person')); ?>" aria-label="<?php echo htmlspecialchars(t('contracts.party.clear_person')); ?>" hidden>&times;</button>
                                    <ul class="person-results" id="customerPersonResults" role="listbox" hidden></ul>
                                </div>
                                <small class="party-hint" id="partyCustomerHint"></small>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="ownerId"><?php echo htmlspecialchars(t('contracts.detail.owner')); ?></label>
                            <select id="ownerId">
                                <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.select_owner')); ?> --</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-section"><?php echo htmlspecialchars(t('contracts.detail.section_dates')); ?></div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="contractStart"><?php echo htmlspecialchars(t('contracts.detail.start_date')); ?></label>
                            <input type="date" id="contractStart">
                        </div>
                        <div class="form-group">
                            <label for="contractEnd"><?php echo htmlspecialchars(t('contracts.detail.end_date')); ?></label>
                            <input type="date" id="contractEnd">
                        </div>
                    </div>
                    <?php
                    // GH #570: the term and the notice period the last day is worked out from.
                    // Before Database Verification, the two boxes as they always were.
                    require_once '../includes/contracts/notice.php';
                    $nt = fn(string $k) => htmlspecialchars(t('contracts.notice.' . $k));
                    if (contractNoticeReady(connectToDatabase())): ?>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="noticeTerm"><?php echo $nt('term'); ?></label>
                            <select id="noticeTerm">
                                <?php foreach (CONTRACT_TERMS as $tk): ?><option value="<?php echo $tk; ?>"><?php echo $nt('term_' . $tk); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group" id="noticeRenewalWrap" hidden>
                            <label for="noticeRenewal"><?php echo $nt('renewal_months'); ?></label>
                            <input type="number" id="noticeRenewal" min="1" max="600" placeholder="<?php echo $nt('renewal_ph'); ?>">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="noticeAmount"><?php echo $nt('notice_period'); ?></label>
                            <div class="notice-pair">
                                <input type="number" id="noticeAmount" min="0" max="3650" placeholder="<?php echo $nt('notice_amount_ph'); ?>">
                                <select id="noticeUnit" aria-label="<?php echo $nt('notice_period'); ?>">
                                    <?php foreach (CONTRACT_NOTICE_UNITS as $u): ?><option value="<?php echo $u; ?>"><?php echo $nt('unit_' . $u); ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="noticeEndOf"><?php echo $nt('end_of'); ?></label>
                            <select id="noticeEndOf">
                                <option value=""><?php echo $nt('end_of_any'); ?></option>
                                <?php foreach (CONTRACT_NOTICE_END as $eo): ?><option value="<?php echo $eo; ?>"><?php echo $nt('end_of_' . $eo); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <div class="lbl"><?php echo $nt('last_day'); ?></div>
                        <div class="notice-calc" id="noticeCalc" aria-live="polite"></div>
                        <label class="notice-tick"><input type="checkbox" id="noticeOverride"> <?php echo $nt('override'); ?></label>
                        <div id="noticeDateWrap" hidden>
                            <input type="date" id="noticeDate" aria-label="<?php echo htmlspecialchars(t('contracts.detail.notice_date')); ?>">
                            <div class="notice-muted"><?php echo $nt('override_hint'); ?></div>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="noticePeriod"><?php echo htmlspecialchars(t('contracts.edit.notice_period_days')); ?></label>
                            <input type="number" id="noticePeriod" min="0" placeholder="<?php echo htmlspecialchars(t('contracts.edit.notice_period_ph')); ?>">
                        </div>
                        <div class="form-group">
                            <label for="noticeDateLegacy"><?php echo htmlspecialchars(t('contracts.detail.notice_date')); ?></label>
                            <input type="date" id="noticeDateLegacy">
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="form-section"><?php echo htmlspecialchars(t('contracts.detail.section_financial')); ?></div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="contractValue"><?php echo htmlspecialchars(t('contracts.detail.contract_value')); ?></label>
                            <input type="number" id="contractValue" step="any" min="0" placeholder="<?php echo htmlspecialchars(t('contracts.edit.contract_value_ph')); ?>">
                        </div>
                        <div class="form-group">
                            <label for="currency"><?php echo htmlspecialchars(t('contracts.edit.currency')); ?></label>
                            <select id="currency">
                                <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.none')); ?> --</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="paymentScheduleId"><?php echo htmlspecialchars(t('contracts.detail.payment_schedule')); ?></label>
                            <select id="paymentScheduleId">
                                <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.none')); ?> --</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="costCentreId"><?php echo htmlspecialchars(t('contracts.detail.cost_centre')); ?></label>
                            <!-- GH #160: a cost centre of the contract's company (System -> Cost Centres). -->
                            <select id="costCentreId">
                                <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.none')); ?> --</option>
                            </select>
                            <small class="party-hint" id="costCentreLegacy" hidden></small>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="locationId"><?php echo htmlspecialchars(t('contracts.detail.location')); ?></label>
                            <!-- GH #311: the site it covers - one of the contract's company's
                                 locations or a shared one (System -> Locations). -->
                            <select id="locationId"><option value=""></option></select>
                        </div>
                    </div>

                    <div class="form-section"><?php echo htmlspecialchars(t('contracts.edit.section_documents')); ?></div>
                    <div class="form-group">
                        <?php require_once __DIR__ . '/../includes/info_tip.php'; /* GH #569: the ⓘ explanations */ ?>
                        <label for="dmsLink"><?php echo htmlspecialchars(t('contracts.edit.dms_link_contract')); ?></label><?php echo infoTipHtml('dms', t('contracts.dp.info.dms')); ?>
                        <input type="url" id="dmsLink" placeholder="https://...">
                    </div>

                    <?php
                    // Attach files, or several links, rather than the single DMS
                    // URL above. That field is left in place for now because
                    // removing it is a migration decision, not a build one — see
                    // the note in the commit. The panel appears only once the
                    // contract exists, since an unsaved record has no id to
                    // attach to.
                    require_once __DIR__ . '/../includes/documents_panel.php';
                    renderDocumentsPanel('contract', (int) $contract_id, '../');
                    ?>

                    <?php
                    // Equipment lives on view.php with the other related sections
                    // (tasks, calendar events), not here. Ed went looking for it on
                    // this page, which is what anybody wanting to CHANGE something
                    // about a contract will do — so rather than explain the
                    // convention, point at it. A signpost, not a second copy of the
                    // panel: two screens managing the same links is how two screens
                    // end up disagreeing.
                    //
                    // Only on a saved contract. A new one has no id, so there is
                    // nothing to link equipment to yet and nowhere to send them.
                    // GH #217: not while Assets is off (or not granted) - view.php hides the section too.
                    if ($contract_id && analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'assets')): ?>
                        <div class="form-section"><?php echo htmlspecialchars(t('contracts.detail.linked_assets')); ?></div>
                        <p class="form-hint">
                            <?php echo t('contracts.edit.equipment_signpost'); ?>
                            <a href="view.php?id=<?php echo (int) $contract_id; ?>#equipment"><?php echo htmlspecialchars(t('contracts.edit.equipment_signpost_link')); ?></a>
                        </p>
                    <?php endif; ?>

                    <div class="form-section"><?php echo htmlspecialchars(t('contracts.detail.section_terms')); ?></div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="termsStatus"><?php echo htmlspecialchars(t('contracts.detail.terms')); ?></label><?php echo infoTipHtml('terms', t('contracts.dp.info.terms')); ?>
                            <select id="termsStatus">
                                <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.none')); ?> --</option>
                                <option value="received"><?php echo htmlspecialchars(t('contracts.terms_status.received')); ?></option>
                                <option value="reviewed"><?php echo htmlspecialchars(t('contracts.terms_status.reviewed')); ?></option>
                                <option value="agreed"><?php echo htmlspecialchars(t('contracts.terms_status.agreed')); ?></option>
                            </select>
                        </div>
                        <div></div>
                    </div>
                    <div class="form-row">
                        <label class="toggle-row">
                            <span class="toggle-switch">
                                <input type="checkbox" id="personalDataTransferred">
                                <span class="toggle-slider"></span>
                            </span>
                            <?php echo htmlspecialchars(t('contracts.detail.personal_data_transferred')); ?>
                        </label><?php echo infoTipHtml('personal', t('contracts.dp.info.personal')); ?>
                        <label class="toggle-row">
                            <span class="toggle-switch">
                                <input type="checkbox" id="dpiaRequired">
                                <span class="toggle-slider"></span>
                            </span>
                            <?php echo htmlspecialchars(t('contracts.detail.dpia_required')); ?>
                        </label><?php echo infoTipHtml('dpia', t('contracts.dp.info.dpia')); ?>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="dpiaCompletedDate"><?php echo htmlspecialchars(t('contracts.detail.dpia_completed_date')); ?></label>
                            <input type="date" id="dpiaCompletedDate">
                        </div>
                        <div class="form-group">
                            <label for="dpiaDmsLink"><?php echo htmlspecialchars(t('contracts.edit.dms_link_dpia')); ?></label>
                            <input type="url" id="dpiaDmsLink" placeholder="https://...">
                        </div>
                    </div>
                    <?php /* GH #569: DPA, TOMs (the supplier's unless this contract has its own) and
                       third-country transfers. Always shown; folded while nothing is assessed. */
                    require_once __DIR__ . '/../includes/contracts/dp_fields.php';
                    if (contractDpReady(connectToDatabase())): ?>
                    <details class="dp-section" id="conDpSection">
                        <summary><?php echo htmlspecialchars(t('contracts.dp.section')); ?></summary>
                        <div class="dp-body"><?php echo contractDpFieldsHtml('con', true); ?><?php echo contractDpTransfersHtml('con'); ?></div>
                    </details>
                    <?php echo contractDpBootstrap(); endif; ?>

                    <div class="form-section" style="margin-top: var(--space-5, 20px);"><?php echo htmlspecialchars(t('contracts.detail.terms_detail')); ?></div>
                    <div id="contractTermsSection" style="display: none;">
                        <div class="terms-tabs" id="termsTabs"></div>
                        <div id="termsPanels"></div>
                    </div>
                    <div id="contractTermsEmpty" class="terms-empty">
                        <?php echo htmlspecialchars(t('contracts.edit.no_term_tabs')); ?> <a href="settings/"><?php echo htmlspecialchars(t('contracts.edit.configure_in_settings')); ?></a>.
                    </div>
                </form>
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" form="contractForm" class="btn btn-primary" id="saveBtn"><?php echo htmlspecialchars(t('common.save')); ?></button>
            <a href="index.php" class="btn btn-secondary"><?php echo htmlspecialchars(t('common.cancel')); ?></a>
        </div>
        </div>
    </div>

    <script>
        const API_BASE = '../api/contracts/';
        const TICKETS_API = '../api/tickets/';
        let contractId = <?php echo json_encode($contract_id); ?>;

        let termTabs = [];
        let termEditorIds = [];

        document.addEventListener('DOMContentLoaded', async function() {
            loadStats();
            populateCurrencies();
            document.getElementById('currency').addEventListener('change', syncContractValueStep);
            await Promise.all([
                loadCustomerCompanies(),
                loadSuppliers(),
                loadAnalysts(),
                loadContractStatuses(),
                loadPaymentSchedules(),
                loadContractTermTabs()
            ]);
            if (contractId) await loadContract();
            await loadCostCentres();
            await loadLocations();
            // A different company means a different list of cost centres and locations.
            document.getElementById('ownerTenantId').addEventListener('change', loadCostCentres);
            document.getElementById('ownerTenantId').addEventListener('change', loadLocations);

            buildTermEditors();
            initTermEditors(() => {
                if (contractId) loadContractTermValues();
            });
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

        /**
         * Every current currency, favourites first (System -> Currencies, GH #189).
         * A new contract starts in the install's default; "None" stays for the
         * contracts that never had one.
         *
         * @param {string} [selected]  the stored code; omitted on a new contract
         */
        function populateCurrencies(selected) {
            Money.fill(document.getElementById('currency'),
                selected !== undefined ? selected : (contractId ? '' : Money.def()),
                { blank: '-- ' + window.t('contracts.edit.none') + ' --' });
            syncContractValueStep();
        }

        /** Native number validation uses the same registry precision as the save service. */
        function syncContractValueStep() {
            const code = document.getElementById('currency').value;
            const decimals = code ? Money.info(code)[2] : 2;
            document.getElementById('contractValue').step = decimals === 0
                ? '1' : (1 / Math.pow(10, decimals)).toFixed(decimals);
        }

        async function loadSuppliers() {
            try {
                const response = await fetch(API_BASE + 'get_suppliers.php');
                const data = await response.json();
                if (data.success) {
                    const select = document.getElementById('supplierId');
                    select.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.edit.select_supplier')) + ' --</option>' +
                        data.suppliers.filter(s => s.is_active).map(s =>
                            `<option value="${s.id}">${escapeHtml(s.legal_name)}</option>`
                        ).join('');
                }
            } catch (error) { console.error('Error loading suppliers:', error); }
        }

        // ── Supplier or customer (#153) ─────────────────────────────────
        let multiCompany = false;
        // ── Cost centre (GH #160) ───────────────────────────────────────
        // The contract's company's active cost centres, plus the one it holds if
        // that has since been made inactive. A choice that is not in the new list
        // (after changing company) falls back to none.
        let contractCostCentreId = null;
        async function loadCostCentres() {
            const sel = document.getElementById('costCentreId');
            const keep = sel.value || contractCostCentreId || '';
            const company = multiCompany ? document.getElementById('ownerTenantId').value : '';
            try {
                const r = await fetch('../api/cost-centres/options.php?' + new URLSearchParams({ company_id: company || '', keep: contractCostCentreId || '' }), { credentials: 'same-origin' });
                const d = await r.json();
                if (!d.success) return;
                sel.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.edit.none')) + ' --</option>'
                    + d.cost_centres.map(c => `<option value="${c.id}">${escapeHtml(c.code + ' ' + c.name)}${c.is_active ? '' : ' (' + escapeHtml(window.t('contracts.edit.cost_centre_inactive')) + ')'}</option>`).join('');
                sel.value = d.cost_centres.some(c => String(c.id) === String(keep)) ? String(keep) : '';
            } catch (e) { /* the box keeps what it had */ }
        }

        // ── Location (GH #311) ──────────────────────────────────────────
        // The contract's company's locations and the shared ones; a choice the
        // new company cannot use (after changing company) falls back to none.
        let contractLocationId = null, contractLocationPath = null;
        async function loadLocations() {
            const sel = document.getElementById('locationId');
            const keep = sel.value || contractLocationId || '';
            const company = multiCompany ? document.getElementById('ownerTenantId').value : '';
            try {
                const r = await fetch('../api/locations/options.php?' + new URLSearchParams({ company_id: company || '' }), { credentials: 'same-origin' });
                const d = await r.json();
                if (!d.success) return;
                sel.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.edit.none')) + ' --</option>'
                    + d.locations.map(l => `<option value="${l.id}">${escapeHtml(l.path)}</option>`).join('');
                sel.value = d.locations.some(l => String(l.id) === String(keep)) ? String(keep) : '';
            } catch (e) { /* the box keeps what it had */ }
        }

        async function loadCustomerCompanies() {
            try {
                const r = await fetch(API_BASE + 'customer_lookup.php');
                const d = await r.json();
                if (!d.success) return;
                multiCompany = d.multi_company;
                // The owning company: every company the analyst can reach, the active one preselected.
                const own = document.getElementById('ownerTenantId');
                document.getElementById('ownerCompanyGroup').hidden = !multiCompany;
                own.innerHTML = d.companies.map(c => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');
                if (d.active_company) own.value = String(d.active_company);
                const sel = document.getElementById('customerTenantId');
                sel.hidden = !multiCompany;
                sel.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.party.select_company')) + ' --</option>' +
                    d.companies.map(c => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');
                document.getElementById('partyCustomerHint').textContent = window.t(multiCompany ? 'contracts.party.hint_multi' : 'contracts.party.hint_single');
            } catch (e) { console.error('Error loading companies:', e); }
        }
        function partyType() { return document.querySelector('input[name="partyType"]:checked').value; }
        function showParty() {
            const customer = partyType() === 'customer';
            document.getElementById('partySupplier').hidden = customer;
            document.getElementById('partyCustomer').hidden = !customer;
        }
        function setPerson(id, label) {
            document.getElementById('customerUserId').value = id || '';
            document.getElementById('customerPersonSearch').value = label || '';
            document.getElementById('customerPersonClear').hidden = !id;
            hidePeople();
        }
        function clearPerson() { setPerson('', ''); document.getElementById('customerPersonSearch').focus(); }
        function clearPersonIfOtherCompany() { if (document.getElementById('customerUserId').value) clearPerson(); }
        function hidePeople() { const ul = document.getElementById('customerPersonResults'); ul.hidden = true; ul.replaceChildren(); }
        let peopleTimer = null, peopleSeq = 0;
        function searchPeople() {
            document.getElementById('customerUserId').value = '';   // typing again means choosing again
            document.getElementById('customerPersonClear').hidden = true;
            clearTimeout(peopleTimer);
            const q = document.getElementById('customerPersonSearch').value.trim();
            if (q.length < 2) { hidePeople(); return; }
            peopleTimer = setTimeout(async () => {
                const seq = ++peopleSeq;
                const tenant = document.getElementById('customerTenantId').value;
                const r = await fetch(API_BASE + 'customer_lookup.php?q=' + encodeURIComponent(q) + (tenant ? '&tenant_id=' + encodeURIComponent(tenant) : ''));
                const d = await r.json();
                if (seq !== peopleSeq) return;
                const ul = document.getElementById('customerPersonResults');
                if (!d.success || !d.people.length) {
                    const li = document.createElement('li'); li.textContent = window.t('contracts.party.no_people'); li.setAttribute('aria-disabled', 'true');
                    ul.replaceChildren(li); ul.hidden = false; return;
                }
                ul.replaceChildren(...d.people.map((p, i) => {
                    const li = document.createElement('li');
                    li.setAttribute('role', 'option'); li.dataset.id = p.id;
                    li.dataset.label = p.name;
                    li.append(document.createTextNode(p.name));
                    const meta = document.createElement('small');
                    meta.textContent = [p.email, multiCompany ? p.company : ''].filter(Boolean).join(' · ');
                    li.append(meta);
                    li.addEventListener('mousedown', (e) => { e.preventDefault(); setPerson(p.id, p.name); });
                    return li;
                }));
                ul.hidden = false;
            }, 220);
        }
        function personKeys(e) {
            const ul = document.getElementById('customerPersonResults');
            const items = Array.from(ul.querySelectorAll('li[role=option]'));
            if (ul.hidden || !items.length) return;
            let i = items.findIndex(li => li.getAttribute('aria-selected') === 'true');
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                i = e.key === 'ArrowDown' ? Math.min(items.length - 1, i + 1) : Math.max(0, i - 1);
                items.forEach((li, n) => li.setAttribute('aria-selected', n === i ? 'true' : 'false'));
            } else if (e.key === 'Enter' && i >= 0) {
                e.preventDefault(); setPerson(items[i].dataset.id, items[i].dataset.label);
            } else if (e.key === 'Escape') { hidePeople(); }
        }
        document.addEventListener('click', (e) => { if (!e.target.closest('.person-picker')) hidePeople(); });

        async function loadAnalysts() {
            try {
                const response = await fetch(TICKETS_API + 'get_analysts.php');
                const data = await response.json();
                if (data.success) {
                    const select = document.getElementById('ownerId');
                    select.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.edit.select_owner')) + ' --</option>' +
                        data.analysts.filter(a => a.is_active).map(a =>
                            `<option value="${a.id}">${escapeHtml(a.full_name)}</option>`
                        ).join('');
                }
            } catch (error) { console.error('Error loading analysts:', error); }
        }

        async function loadContractStatuses() {
            try {
                const response = await fetch(API_BASE + 'get_contract_statuses.php');
                const data = await response.json();
                if (data.success) {
                    const select = document.getElementById('contractStatusId');
                    select.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.edit.none')) + ' --</option>' +
                        data.contract_statuses.filter(s => s.is_active).map(s =>
                            `<option value="${s.id}">${escapeHtml(s.name)}</option>`
                        ).join('');
                }
            } catch (error) { console.error('Error loading contract statuses:', error); }
        }

        async function loadPaymentSchedules() {
            try {
                const response = await fetch(API_BASE + 'get_payment_schedules.php');
                const data = await response.json();
                if (data.success) {
                    const select = document.getElementById('paymentScheduleId');
                    select.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.edit.none')) + ' --</option>' +
                        data.payment_schedules.filter(p => p.is_active).map(p =>
                            `<option value="${p.id}">${escapeHtml(p.name)}</option>`
                        ).join('');
                }
            } catch (error) { console.error('Error loading payment schedules:', error); }
        }

        async function loadContract() {
            try {
                const response = await fetch(API_BASE + 'get_contract.php?id=' + contractId);
                const data = await response.json();
                if (data.success) {
                    const c = data.contract;
                    if (c.tenant_id) document.getElementById('ownerTenantId').value = String(c.tenant_id);
                    document.getElementById('contractNumber').value = c.contract_number;
                    document.getElementById('title').value = c.title;
                    document.getElementById('description').value = c.description || '';
                    document.getElementById('supplierId').value = c.supplier_id || '';
                    document.querySelector('input[name="partyType"][value="' + (c.party_type === 'customer' ? 'customer' : 'supplier') + '"]').checked = true;
                    document.getElementById('customerTenantId').value = c.customer_tenant_id || '';
                    setPerson(c.customer_user_id || '', c.customer_person_name || '');
                    showParty();
                    document.getElementById('ownerId').value = c.contract_owner_id || '';
                    document.getElementById('contractStatusId').value = c.contract_status_id || '';
                    document.getElementById('contractStart').value = c.contract_start || '';
                    document.getElementById('contractEnd').value = c.contract_end || '';
                    if (document.getElementById('noticePeriod')) document.getElementById('noticePeriod').value = c.notice_period_days || '';
                    // GH #570: noticeDate is the by-hand date of the notice terms; noticeDateLegacy the box before Verification.
                    (document.getElementById('noticeDate') || document.getElementById('noticeDateLegacy')).value = c.notice_date || '';
                    if (window.ContractNotice) ContractNotice.fill(c);   // GH #570
                    document.getElementById('contractValue').value = c.contract_value || '';
                    populateCurrencies(c.currency || '');
                    document.getElementById('paymentScheduleId').value = c.payment_schedule_id || '';
                    contractCostCentreId = c.cost_centre_id || null;
                    contractLocationId = c.location_id || null;
                    contractLocationPath = c.location_path || null;
                    // Typed in before 3.5.0 and matching no cost centre code: shown, so it
                    // is not lost, until somebody chooses a real one.
                    const legacy = document.getElementById('costCentreLegacy');
                    legacy.hidden = !(c.cost_centre && !c.cost_centre_id);
                    legacy.textContent = legacy.hidden ? '' : window.t('contracts.edit.cost_centre_previous', { text: c.cost_centre });
                    document.getElementById('dmsLink').value = c.dms_link || '';
                    document.getElementById('termsStatus').value = c.terms_status || '';
                    document.getElementById('personalDataTransferred').checked = !!c.personal_data_transferred;
                    document.getElementById('dpiaRequired').checked = !!c.dpia_required;
                    document.getElementById('dpiaCompletedDate').value = c.dpia_completed_date || '';
                    document.getElementById('dpiaDmsLink').value = c.dpia_dms_link || '';
                    if (window.ContractDp) {   // GH #569
                        ContractDp.fillContract(c.data_protection, c.supplier_trading_name || c.supplier_name || '');
                        const det = document.getElementById('conDpSection');
                        if (det && c.data_protection) det.open = !!c.data_protection.assessed;
                    }
                }
            } catch (error) { console.error('Error loading contract:', error); }
        }

        document.getElementById('contractForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const saveBtn = document.getElementById('saveBtn');
            saveBtn.disabled = true;
            saveBtn.textContent = window.t('common.saving');

            const payload = {
                tenant_id: multiCompany ? (document.getElementById('ownerTenantId').value || null) : null,
                contract_number: document.getElementById('contractNumber').value.trim(),
                title: document.getElementById('title').value.trim(),
                description: document.getElementById('description').value.trim(),
                party_type: partyType(),
                supplier_id: partyType() === 'supplier' ? (document.getElementById('supplierId').value || null) : null,
                customer_tenant_id: partyType() === 'customer' ? (document.getElementById('customerTenantId').value || null) : null,
                customer_user_id: partyType() === 'customer' ? (document.getElementById('customerUserId').value || null) : null,
                contract_owner_id: document.getElementById('ownerId').value || null,
                contract_status_id: document.getElementById('contractStatusId').value || null,
                contract_start: document.getElementById('contractStart').value || null,
                contract_end: document.getElementById('contractEnd').value || null,
                // GH #570: ContractNotice.read() replaces both when the notice terms are there.
                notice_period_days: document.getElementById('noticePeriod') ? (document.getElementById('noticePeriod').value || null) : undefined,
                notice_date: (document.getElementById('noticeDate') || document.getElementById('noticeDateLegacy')).value || null,
                contract_value: document.getElementById('contractValue').value || null,
                currency: document.getElementById('currency').value || null,
                payment_schedule_id: document.getElementById('paymentScheduleId').value || null,
                cost_centre_id: document.getElementById('costCentreId').value || null,
                location_id: document.getElementById('locationId').value || null,
                dms_link: document.getElementById('dmsLink').value.trim(),
                terms_status: document.getElementById('termsStatus').value || null,
                personal_data_transferred: document.getElementById('personalDataTransferred').checked ? 1 : 0,
                dpia_required: document.getElementById('dpiaRequired').checked ? 1 : 0,
                dpia_completed_date: document.getElementById('dpiaCompletedDate').value || null,
                dpia_dms_link: document.getElementById('dpiaDmsLink').value.trim(),
                is_active: 1
            };
            if (window.ContractDp) Object.assign(payload, ContractDp.readContract());   // GH #569
            if (window.ContractNotice) Object.assign(payload, ContractNotice.read());   // GH #570
            if (contractId) payload.id = parseInt(contractId);

            try {
                const response = await fetch(API_BASE + 'save_contract.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await response.json();
                if (data.success) {
                    const savedId = contractId || data.id;

                    // Save terms if any editors exist
                    if (termEditorIds.length > 0) {
                        const terms = termTabs.map(tab => ({
                            term_tab_id: tab.id,
                            content: tinymce.get('termEditor_' + tab.id)?.getContent() || ''
                        }));
                        await fetch(API_BASE + 'save_contract_terms.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ contract_id: parseInt(savedId), terms })
                        });
                    }

                    if (contractId) {
                        showToast(window.t('contracts.edit.toast_saved'), 'success');
                    } else {
                        window.location.href = 'view.php?id=' + savedId;
                    }
                } else {
                    showToast(window.t('contracts.detail.error_prefix') + ' ' + data.error, 'error');
                }
            } catch (error) {
                showToast(window.t('contracts.edit.toast_save_failed'), 'error');
            }

            saveBtn.disabled = false;
            saveBtn.textContent = window.t('common.save');
        });

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // Contract Terms
        async function loadContractTermTabs() {
            try {
                const response = await fetch(API_BASE + 'get_contract_term_tabs.php');
                const data = await response.json();
                if (data.success) {
                    termTabs = data.contract_term_tabs.filter(t => t.is_active);
                }
            } catch (error) { console.error('Error loading contract term tabs:', error); }
        }

        function buildTermEditors() {
            if (termTabs.length === 0) {
                document.getElementById('contractTermsSection').style.display = 'none';
                document.getElementById('contractTermsEmpty').style.display = '';
                return;
            }

            document.getElementById('contractTermsSection').style.display = '';
            document.getElementById('contractTermsEmpty').style.display = 'none';

            const tabsContainer = document.getElementById('termsTabs');
            const panelsContainer = document.getElementById('termsPanels');
            termEditorIds = [];

            tabsContainer.innerHTML = termTabs.map((tab, i) =>
                `<button type="button" class="terms-tab ${i === 0 ? 'active' : ''}" data-tab-id="${tab.id}" onclick="switchTermTab(${tab.id})">${escapeHtml(tab.name)}</button>`
            ).join('');

            panelsContainer.innerHTML = termTabs.map((tab, i) => {
                const editorId = 'termEditor_' + tab.id;
                termEditorIds.push(editorId);
                return `<div class="terms-panel ${i === 0 ? 'active' : ''}" id="termPanel_${tab.id}"><textarea id="${editorId}"></textarea></div>`;
            }).join('');
        }

        function switchTermTab(tabId) {
            document.querySelectorAll('.terms-tab').forEach(btn => btn.classList.remove('active'));
            document.querySelector('.terms-tab[data-tab-id="' + tabId + '"]').classList.add('active');
            document.querySelectorAll('.terms-panel').forEach(p => p.classList.remove('active'));
            document.getElementById('termPanel_' + tabId).classList.add('active');
        }

        function initTermEditors(callback) {
            if (termEditorIds.length === 0) { if (callback) callback(); return; }

            let initialized = 0;
            const total = termEditorIds.length;

            const tinyDark = (document.documentElement.getAttribute('data-theme-mode')||'light')==='dark';
            // The same gate mobile.js uses. Read once at init; an editor is not
            // rebuilt on resize, and a desktop browser dragged narrow is not a
            // case worth re-initialising a TinyMCE instance for.
            const tinyIsPhone = window.matchMedia('(max-width: 768px)').matches;
            termEditorIds.forEach(id => {
                tinymce.init({
                    // Plugins and skins load without the page's ?v=, so a browser could pair a new
                    // editor with old cached plugins after an update. TinyMCE's own version stamps them.
                    cache_suffix: '?v=' + tinymce.majorVersion + '.' + tinymce.minorVersion,
                    selector: '#' + id,
                    license_key: 'gpl',
                    height: 300,
                    menubar: false,
                    skin: tinyDark ? 'oxide-dark' : 'oxide',
                    content_css: tinyDark ? 'dark' : 'default',
                    plugins: ['advlist', 'autolink', 'lists', 'link', 'table', 'wordcount', 'fullscreen'],
                    // The DESKTOP toolbar is the existing one with `fullscreen`
                    // appended, which is exactly where lms-editor.js — the only
                    // other editor in the product that offers it — puts it. So a
                    // desktop user gets one new button on the end and nothing
                    // else moves.
                    //
                    // ⚠️ On a phone that position is useless, and it was measured
                    // rather than assumed: at 360px TinyMCE's own overflow
                    // collapsed the bar to `undo redo …` and buried the button
                    // inside the "…" popup — the worst place for the one control
                    // that rescues a 300px editor on a small screen. So the
                    // phone gets it FIRST, where it survives any collapse.
                    //
                    // Gated on matchMedia for the same reason every other mobile
                    // behaviour in this product is: above 768px this branch does
                    // not run and the desktop editor is byte-identical.
                    toolbar: tinyIsPhone
                        ? 'fullscreen | undo redo | blocks | bold italic underline | bullist numlist | link table | removeformat'
                        : 'undo redo | blocks | bold italic underline | bullist numlist | link table | removeformat | fullscreen',
                    // Sliding keeps the buttons in order behind a chevron rather
                    // than in a popup that covers the text. Phone only — on a
                    // wide screen nothing collapses, so this would be invisible
                    // either way, and "invisible either way" is not a reason to
                    // change a desktop setting.
                    toolbar_mode: tinyIsPhone ? 'sliding' : 'floating',
                    // 🔴 The 16px is NOT cosmetic. iOS Safari zooms on focus for
                    // any field under 16px, and in a full-screen editor that
                    // spills the layout wide, makes Safari reflow to desktop
                    // width and stops `max-width: 768px` matching at all — the
                    // whole mobile layer switches off (iOS lesson #1).
                    // CSS cannot reach inside a TinyMCE iframe, so it has to be
                    // set here. Keyed on `pointer: coarse` rather than a width
                    // query, exactly as inbox.js does it: a width query is
                    // unreliable inside an iframe, and this way the desktop
                    // editor stays at 14px and is byte-identical.
                    content_style: 'body { font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; color: ' + (tinyDark ? '#e6e8eb' : '#333') + '; } @media (pointer: coarse) { body { font-size: 16px; } }',
                    setup: function(editor) {
                        editor.on('init', function() {
                            initialized++;
                            if (initialized === total && callback) callback();
                        });
                    }
                });
            });
        }

        async function loadContractTermValues() {
            if (!contractId) return;
            try {
                const response = await fetch(API_BASE + 'get_contract_terms.php?contract_id=' + contractId);
                const data = await response.json();
                if (data.success) {
                    data.contract_terms.forEach(tv => {
                        const editor = tinymce.get('termEditor_' + tv.term_tab_id);
                        if (editor) editor.setContent(tv.content || '');
                    });
                }
            } catch (error) { console.error('Error loading contract term values:', error); }
        }

    </script>
    <script src="../assets/js/contract-dp.js?v=2"></script>
    <script src="../assets/js/contract-notice.js?v=2"></script>
    <script>ContractNotice.init('../api/contracts/');   /* GH #570 */</script>
    <script src="../assets/js/info-tip.js?v=2"></script>
    <script>
        // GH #569: a new contract starts with its supplier's DPA and TOMs, nothing assessed.
        if (window.ContractDp && !new URLSearchParams(location.search).get('id')) {
            ContractDp.fillContract({ dpa: { source: 'supplier' }, toms: { source: 'supplier' }, own: {}, has_supplier: true,
                transfer_state: 'not_assessed', transfers: [], open: [], assessed: false }, '');
        }
    </script>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
