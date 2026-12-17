<?php
/**
 * Contracts Module - Dashboard with sidebar
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('contracts');

$current_page = 'dashboard';
$path_prefix = '../';
$translationNamespaces = ['common', 'contracts'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('contracts')); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=31">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
    <style>
        body { --accent: var(--con-accent, #f59e0b); --accent-hover: var(--con-accent-hover, #d97706); --on-accent: var(--con-on-accent, #fff); }

        /* Sidebar layout */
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
            padding: 30px;
        }

        .sidebar-section { margin-bottom: var(--space-6, 24px); }
        .sidebar-section h3 {
            font-size: var(--font-size-lg, 14px); font-weight: 600; color: var(--text, #333);
            margin: 0 0 var(--space-3, 12px) 0;
        }

        .sidebar-search-btn {
            width: 100%;
            padding: 10px var(--space-4, 16px);
            background: var(--surface, white);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            color: var(--text-dim, #888);
            cursor: pointer;
            text-align: left;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
        }
        .sidebar-search-btn:hover { border-color: var(--con-accent, #f59e0b); color: var(--text, #333); }
        .sidebar-search-btn svg { width: 16px; height: 16px; flex-shrink: 0; }

        .sidebar-stat {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px var(--space-3, 12px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            color: var(--text, #333);
            cursor: default;
            margin-bottom: var(--space-1, 4px);
        }
        .sidebar-stat .stat-value {
            font-weight: 700;
            font-size: var(--font-size-xl, 16px);
        }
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
            display: block;
            width: 100%;
            padding: 10px var(--space-4, 16px);
            background: var(--con-accent, #f59e0b);
            color: white;
            border: none;
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 500;
            cursor: pointer;
            transition: background 0.2s;
            text-align: center;
            text-decoration: none;
            box-sizing: border-box;
        }
        .sidebar-add-btn:hover { background: var(--con-accent-hover, #d97706); }

        /* Main content */
        .section-card {
            background: var(--surface, #fff); border-radius: var(--radius-xl, 10px);
            box-shadow: 0 2px 8px rgba(0,0,0,0.06); overflow: hidden;
        }
        .section-card .section-header {
            display: flex; justify-content: space-between; align-items: center;
            padding: 18px var(--space-6, 24px); border-bottom: 1px solid var(--border-soft, #eee);
        }
        .section-card .section-header h2 { margin: 0; font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--text, #333); }

        .section-card table { width: 100%; border-collapse: collapse; }
        .section-card table th {
            text-align: left; padding: var(--space-3, 12px) var(--space-6, 24px); font-size: var(--font-size-sm, 12px); font-weight: 600;
            color: var(--text-dim, #888); text-transform: uppercase; letter-spacing: 0.5px;
            border-bottom: 1px solid var(--border-soft, #eee); background: var(--surface-2, #fafafa);
        }
        .section-card table td {
            padding: 14px var(--space-6, 24px); font-size: var(--font-size-lg, 14px); color: var(--text, #333); border-bottom: 1px solid var(--border-soft, #f0f0f0);
        }
        .section-card table tr:last-child td { border-bottom: none; }
        .section-card table tr:hover { background: var(--surface-hover, #fafafa); }

        /* Canonical pill shape (matches .status-badge in inbox.css); the
           active/expired/expiring colours are contract-lifecycle specific. */
        .status-badge { display: inline-block; padding: var(--space-1, 4px) var(--space-2, 8px); border-radius: 3px; font-size: var(--font-size-sm, 12px); font-weight: 500; }
        .status-badge.active { background: #d4edda; color: #155724; }
        .status-badge.expired { background: #f8d7da; color: #721c24; }
        .status-badge.expiring { background: #fff3cd; color: #856404; }

        .action-btn {
            background: none; border: 1px solid var(--border, #ddd); color: var(--text-muted, #666); cursor: pointer;
            padding: 6px; margin-right: var(--space-1, 4px); border-radius: var(--radius-sm, 4px);
            display: inline-flex; align-items: center; justify-content: center; transition: all 0.2s;
        }
        .action-btn:hover { background: var(--surface-hover, #f0f0f0); border-color: var(--con-accent, #f59e0b); color: var(--con-accent, #f59e0b); }
        .action-btn svg { width: 16px; height: 16px; }

        .empty-state { text-align: center; padding: 40px; color: var(--text-dim, #999); }

        /* Search Modal - amber overrides */
        .search-modal-header { background: var(--con-accent, #f59e0b); }
        .search-field input:focus { border-color: var(--con-accent, #f59e0b); }

        .search-result-item { cursor: pointer; }
        .search-result-item:hover { background: #fff7ed; border-color: var(--con-accent, #f59e0b); }
        .search-result-type {
            display: inline-block; padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px); font-weight: 600; text-transform: uppercase; letter-spacing: 0.3px;
            margin-right: var(--space-2, 8px);
        }
        .search-result-type.contract { background: #fff3cd; color: #856404; }
        .search-result-type.supplier { background: #d4edda; color: #155724; }
        .search-result-type.contact { background: #d6e9f8; color: #1a5276; }
        .search-result-title { font-weight: 600; color: var(--text, #333); font-size: var(--font-size-lg, 14px); }
        .search-result-meta { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); margin-top: var(--space-1, 4px); }

        /* Dark-mode overrides for pale amber tints (light values kept hardcoded) */
        [data-theme-mode="dark"] .sidebar-link:hover { background: #3a2e12; }
        [data-theme-mode="dark"] .search-result-item:hover { background: #3a2e12; }
        /* Supplier or customer (#153) */
        .party-filter { font: inherit; font-size: var(--font-size-md, 13px); padding: 5px var(--space-2, 8px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); background: var(--surface, #fff); color: var(--text, #333); }
        .party-badge { display: inline-block; margin-left: 6px; padding: 1px 7px; border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 600; background: var(--con-accent-soft, #fef3c7); color: var(--text, #333); vertical-align: 1px; }
        .row-company { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #777); margin-top: 2px; }
    </style>
    <!-- Mobile layer: linked AFTER this page's own <style> so its @media rules win on ties. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=196">
</head>
<body data-mobile-module="contracts" data-mobile-page="contracts-list">
    <?php include 'includes/header.php'; ?>
    <?php /* New contract moved from the bottom of the sidebar to the action row
             (#185) - on a phone too, where it was in the footer bar. */
          require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('contracts.nav.contracts'), [actionRowNew('edit.php', t('contracts.list.new_contract'), true)]); ?>

    <div class="contracts-layout">
        <!-- Left Sidebar -->
        <div class="contracts-sidebar">
            <div class="sidebar-section">
                <button class="sidebar-search-btn" onclick="openSearchModal()">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    <?php echo htmlspecialchars(t('contracts.list.search_placeholder_short')); ?>
                </button>
            </div>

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
                <h3><?php echo htmlspecialchars(t('contracts.list.quick_links')); ?></h3>
                <div class="sidebar-links">
                    <a href="suppliers/" class="sidebar-link">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>
                        <?php echo htmlspecialchars(t('contracts.nav.suppliers')); ?>
                    </a>
                    <a href="contacts/" class="sidebar-link">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                        <?php echo htmlspecialchars(t('contracts.nav.contacts')); ?>
                    </a>
                    <a href="rfp-builder/" class="sidebar-link">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><path d="M9 13h6"></path><path d="M9 17h6"></path></svg>
                        <?php echo htmlspecialchars(t('contracts.nav.rfp_builder')); ?>
                    </a>
                    <a href="settings/" class="sidebar-link">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1.08-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        <?php echo htmlspecialchars(t('contracts.nav.settings')); ?>
                    </a>
                </div>
            </div>

        </div>

        <!-- Main Content -->
        <div class="contracts-main">
            <div class="section-card">
                <div class="section-header">
                    <div class="email-list-title-wrap">
                        <h2><?php echo htmlspecialchars(t('contracts.nav.contracts')); ?></h2>
                        <?php /* The filter a Watchtower link opened the list with (discussion #388) - shown so a short list is never a mystery. */ ?>
                        <span class="view-filter-chips" id="watchFilterChips"></span>
                    </div>
                    <select id="partyFilter" class="party-filter" onchange="loadContracts()" aria-label="<?php echo htmlspecialchars(t('contracts.party.filter')); ?>">
                        <option value=""><?php echo htmlspecialchars(t('contracts.party.filter_all')); ?></option>
                        <option value="supplier"><?php echo htmlspecialchars(t('contracts.party.filter_supplier')); ?></option>
                        <option value="customer"><?php echo htmlspecialchars(t('contracts.party.filter_customer')); ?></option>
                    </select>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th><?php echo htmlspecialchars(t('contracts.list.col_number')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.list.col_title')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.party.col_with')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.list.col_owner')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.list.col_end_date')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.list.col_status')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.list.col_actions')); ?></th>
                        </tr>
                    </thead>
                    <tbody id="contractsList">
                        <tr><td colspan="7" class="empty-state"><?php echo htmlspecialchars(t('common.loading')); ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Search Modal -->
    <div class="search-modal" id="searchModal">
        <div class="search-modal-header">
            <span><?php echo htmlspecialchars(t('contracts.list.search_title')); ?></span>
            <button class="search-modal-close" onclick="closeSearchModal()">&times;</button>
        </div>
        <div class="search-modal-body">
            <div class="search-field">
                <input type="text" id="searchInput" placeholder="<?php echo htmlspecialchars(t('contracts.list.search_placeholder')); ?>" oninput="debounceSearch()">
            </div>
            <div id="searchResults" style="margin-top: var(--space-4, 16px);"></div>
        </div>
    </div>

    <script>
        const API_BASE = '../api/contracts/';
        let searchTimer = null;

        document.addEventListener('DOMContentLoaded', function() {
            loadStats();
            loadContracts();
        });

        // Stats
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

        // Watchtower's Contracts card links here already filtered (discussion #388):
        // ?expiring=N (ending within N days) or ?notice=N (notice date within N days).
        // The server applies the card's own conditions; this only carries the number
        // across and shows it as a chip, so a short list is never a mystery.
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
            const label = window.t('contracts.watch_filter.' + watchFilter.key, { days: watchFilter.days });
            box.innerHTML = '<button type="button" class="view-filter-chip" onclick="clearWatchFilter()" title="' + escapeHtml(window.t('contracts.watch_filter.remove')) + '" aria-label="' + escapeHtml(window.t('contracts.watch_filter.remove') + ': ' + label) + '">' + escapeHtml(label) + ' &#x2715;</button>';
        }

        /** Removes the Watchtower filter: back to the full list, and off the address so a reload stays unfiltered. */
        function clearWatchFilter() {
            watchFilterOn = false;
            try { const u = new URL(location.href); u.searchParams.delete(watchFilter.key); history.replaceState(null, '', u); } catch (e) { /* the list still clears */ }
            renderWatchFilterChip();
            loadContracts();
        }

        // Contract list
        async function loadContracts() {
            try {
                renderWatchFilterChip();
                const party = (document.getElementById('partyFilter') || {}).value || '';
                const qs = new URLSearchParams();
                if (party) qs.set('party', party);
                if (watchFilterOn) qs.set(watchFilter.key, String(watchFilter.days));
                const response = await fetch(API_BASE + 'get_contracts.php' + (qs.toString() ? '?' + qs.toString() : ''));
                const data = await response.json();
                if (data.success) {
                    renderContracts(data.contracts);
                } else {
                    document.getElementById('contractsList').innerHTML =
                        '<tr><td colspan="7" class="empty-state" style="color:#d13438;">' + escapeHtml(window.t('contracts.list.error_prefix')) + ' ' + escapeHtml(data.error) + '</td></tr>';
                }
            } catch (error) {
                document.getElementById('contractsList').innerHTML =
                    '<tr><td colspan="7" class="empty-state" style="color:#d13438;">' + escapeHtml(window.t('contracts.list.load_failed')) + '</td></tr>';
            }
        }

        function renderContracts(contracts) {
            const tbody = document.getElementById('contractsList');
            if (contracts.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" class="empty-state">' + escapeHtml(window.t('contracts.list.empty')) + '</td></tr>';
                return;
            }
            // Name each contract's company only when the list holds more than one
            // (the "All companies" view) - in one company it would say the same thing on every row.
            const manyCompanies = new Set(contracts.map(c => c.tenant_id)).size > 1;
            tbody.innerHTML = contracts.map(c => {
                const status = getContractStatus(c);
                return `
                    <tr>
                        <td><strong>${escapeHtml(c.contract_number)}</strong></td>
                        <td>${escapeHtml(c.title)}${manyCompanies && c.company_name ? '<div class="row-company">' + escapeHtml(c.company_name) + '</div>' : ''}</td>
                        <td>${escapeHtml(c.party_label || '-')}${c.party_type === 'customer' ? ' <span class="party-badge">' + escapeHtml(window.t('contracts.party.customer')) + '</span>' : ''}</td>
                        <td>${escapeHtml(c.owner_name || '-')}</td>
                        <td>${formatDate(c.contract_end)}</td>
                        <td><span class="status-badge ${status.class}">${status.label}</span></td>
                        <td>
                            <a href="view.php?id=${c.id}" class="action-btn" title="${escapeHtml(window.t('contracts.actions.view'))}">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            </a>
                            <a href="edit.php?id=${c.id}" class="action-btn" title="${escapeHtml(window.t('contracts.actions.edit'))}">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                            </a>
                        </td>
                    </tr>
                `;
            }).join('');
        }

        /**
         * The badge a contract shows in the list and on its own page.
         *
         * 🔑 THE COLOUR COMES FROM THE DATES. THE WORDS COME FROM THE STATUS.
         * Those are two different questions, and this used to answer both with
         * the status: any contract that had one was painted green. So a
         * contract three weeks from its end date, correctly marked with the
         * "Expiring Soon" status the product ships with, rendered as a GREEN
         * badge reading "Expiring Soon" - and the only way to get the amber
         * one was to leave the status empty. Choosing the right status made
         * the badge wrong, which is the wrong way round for a register whose
         * whole job is telling you what is about to lapse.
         *
         * The end date is a fact, so it decides the colour. The status is the
         * operator's own word for where the paperwork has got to - Draft, In
         * Negotiation, Renewal Pending - so it decides the label. A contract
         * can be both "Renewal Pending" and three weeks from expiry, and now
         * it looks like both at once.
         *
         * ⚠️ Never key on the status NAME. contract_statuses is editable in
         * Settings and it is translated, so "Expiring Soon" is not a value
         * this code can test for - it is whatever this operator happened to
         * type. Same trap as the hardcoded status names in Watchtower.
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
            // word wins. A status nobody remembered to change - "Active" on an
            // agreement that lapsed in March - would otherwise be printed onto
            // a red badge and read as a live contract.
            if (c.contract_status_name && cls !== 'expired') label = c.contract_status_name;

            return { class: cls, label: label };
        }

        // Search
        function openSearchModal() {
            document.getElementById('searchModal').classList.add('active');
            document.getElementById('searchInput').value = '';
            document.getElementById('searchResults').innerHTML = '';
            setTimeout(() => document.getElementById('searchInput').focus(), 100);
        }

        function closeSearchModal() {
            document.getElementById('searchModal').classList.remove('active');
        }

        function debounceSearch() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(performSearch, 300);
        }

        async function performSearch() {
            const query = document.getElementById('searchInput').value.trim();
            const resultsDiv = document.getElementById('searchResults');

            if (query.length < 2) {
                resultsDiv.innerHTML = '<div class="search-results-empty">' + escapeHtml(window.t('contracts.list.search_min_chars')) + '</div>';
                return;
            }

            resultsDiv.innerHTML = '<div class="search-results-empty">' + escapeHtml(window.t('contracts.list.searching')) + '</div>';

            try {
                const [contractsRes, suppliersRes, contactsRes] = await Promise.all([
                    fetch(API_BASE + 'get_contracts.php?search=' + encodeURIComponent(query)),
                    fetch(API_BASE + 'get_suppliers.php?search=' + encodeURIComponent(query)),
                    fetch(API_BASE + 'get_contacts.php?search=' + encodeURIComponent(query))
                ]);

                const [contractsData, suppliersData, contactsData] = await Promise.all([
                    contractsRes.json(), suppliersRes.json(), contactsRes.json()
                ]);

                let results = [];

                if (contractsData.success) {
                    contractsData.contracts.forEach(c => {
                        results.push({
                            type: 'contract',
                            title: c.contract_number + ' — ' + c.title,
                            meta: [c.party_label, c.owner_name].filter(Boolean).join(' | ') || window.t('contracts.list.no_supplier'),
                            url: 'view.php?id=' + c.id
                        });
                    });
                }

                if (suppliersData.success) {
                    const q = query.toLowerCase();
                    suppliersData.suppliers.filter(s =>
                        (s.legal_name && s.legal_name.toLowerCase().includes(q)) ||
                        (s.trading_name && s.trading_name.toLowerCase().includes(q)) ||
                        (s.city && s.city.toLowerCase().includes(q))
                    ).forEach(s => {
                        results.push({
                            type: 'supplier',
                            title: s.legal_name + (s.trading_name ? ' (t/a ' + s.trading_name + ')' : ''),
                            meta: [s.supplier_type_name, s.city].filter(Boolean).join(' | ') || window.t('contracts.search.type_supplier'),
                            url: 'suppliers/'
                        });
                    });
                }

                if (contactsData.success) {
                    const q = query.toLowerCase();
                    contactsData.contacts.filter(c =>
                        (c.first_name + ' ' + c.surname).toLowerCase().includes(q) ||
                        (c.email && c.email.toLowerCase().includes(q)) ||
                        (c.job_title && c.job_title.toLowerCase().includes(q))
                    ).forEach(c => {
                        results.push({
                            type: 'contact',
                            title: c.first_name + ' ' + c.surname + (c.job_title ? ' — ' + c.job_title : ''),
                            meta: [c.supplier_name, c.email].filter(Boolean).join(' | ') || window.t('contracts.search.type_contact'),
                            url: 'contacts/'
                        });
                    });
                }

                if (results.length === 0) {
                    resultsDiv.innerHTML = '<div class="search-results-empty">' + escapeHtml(window.t('contracts.list.no_results')) + '</div>';
                    return;
                }

                const countLabel = results.length === 1
                    ? window.t('contracts.list.result_count_one', { n: results.length })
                    : window.t('contracts.list.result_count_other', { n: results.length });

                resultsDiv.innerHTML =
                    '<div class="search-results-count">' + escapeHtml(countLabel) + '</div>' +
                    '<div class="search-results">' +
                    results.map(r => `
                        <div class="search-result-item" onclick="window.location.href='${r.url}'">
                            <div>
                                <span class="search-result-type ${r.type}">${escapeHtml(window.t('contracts.search.type_' + r.type))}</span>
                                <span class="search-result-title">${escapeHtml(r.title)}</span>
                            </div>
                            <div class="search-result-meta">${escapeHtml(r.meta)}</div>
                        </div>
                    `).join('') +
                    '</div>';

            } catch (error) {
                resultsDiv.innerHTML = '<div class="search-results-empty" style="color:#d13438;">' + escapeHtml(window.t('contracts.list.search_failed')) + '</div>';
            }
        }

        // Close search modal on escape. Kept as-is; the shared helper below
        // registers the same key, and both routes call the same close.
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeSearchModal();
        });

        // Clicking away closes the panel if the analyst turned that on
        // (System > Preferences > Display). #144. No reading-pane exception:
        // clicking a result navigates to the contract, so the panel goes anyway.
        document.addEventListener('DOMContentLoaded', function () {
            if (window.initSearchPanelDismiss && document.getElementById('searchModal')) {
                window.initSearchPanelDismiss({ panelId: 'searchModal', close: closeSearchModal });
            }
        });

        // Helpers
        function formatDate(dateStr) {
            if (!dateStr) return '-';
            const d = new Date(dateStr);
            return fmtNaiveDate(d);
        }

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
    </script>
    <script src="../assets/js/mobile.js?v=87"></script>
</body>
</html>
