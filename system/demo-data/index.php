<?php
/**
 * System - Demo Data Import
 * Per-module import of realistic sample data for evaluation and testing.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/demo_data.php';   // DEMO_MODULES - which cards' Import buttons unlock with Core
I18n::initFromSession();
Tz::init();

$current_page = 'demo-data';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . $path_prefix . 'auth/login.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.demo.heading'))); ?></title>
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

        .demo-container {
            height: calc(100vh - 48px);
            overflow-y: auto;
        }

        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */

        .warning-card {
            background: #fff8e1;
            border: 1px solid #ffe082;
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-4, 16px) var(--space-5, 20px);
            margin-bottom: var(--space-6, 24px);
            display: flex;
            align-items: flex-start;
            gap: var(--space-3, 12px);
        }

        .warning-card svg { color: #f9a825; flex-shrink: 0; margin-top: 2px; }

        .warning-card .warning-text {
            font-size: var(--font-size-md, 13px);
            color: #6d4c00;
            line-height: 1.5;
        }

        .warning-card .warning-text strong { color: #e65100; }

        .tip-card {
            background: #e8f4fd;
            border: 1px solid #90caf9;
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-3, 12px) var(--space-4, 16px);
            margin-bottom: var(--space-6, 24px);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .tip-card svg { color: #1976d2; flex-shrink: 0; }

        .tip-card .tip-text {
            font-size: var(--font-size-md, 13px);
            color: #1565c0;
            line-height: 1.4;
        }

        .tip-card .tip-text strong { color: #0d47a1; }

        .section-label {
            font-size: var(--font-size-xs, 11px);
            text-transform: uppercase;
            letter-spacing: 1px;
            color: var(--text-dim, #888);
            margin: 0 0 var(--space-3, 12px) 0;
            font-weight: 600;
        }

        /* Core card - full width, highlighted */
        .core-card {
            background: var(--surface, #fff);
            border: 2px solid var(--sys-accent, #546e7a);
            border-radius: var(--radius-xl, 10px);
            padding: var(--space-5, 20px) var(--space-6, 24px);
            margin-bottom: 28px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 8px var(--shadow, rgba(0,0,0,0.06));
        }

        .core-card .core-info h3 {
            margin: 0 0 var(--space-1, 4px) 0;
            font-size: var(--font-size-xl, 16px);
            color: var(--text, #333);
        }

        .core-card .core-info p {
            margin: 0;
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
        }

        .core-card .core-info .core-detail {
            margin: var(--space-2, 8px) 0 0 0;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
        }

        /* Module grid */
        .module-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: var(--space-4, 16px);
            margin-bottom: var(--space-6, 24px);
        }

        .module-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: 18px var(--space-5, 20px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
            display: flex;
            flex-direction: column;
        }

        .module-card h4 {
            margin: 0 0 var(--space-1, 4px) 0;
            font-size: var(--font-size-lg, 14px);
            color: var(--text, #333);
        }

        .module-card .module-desc {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            margin: 0 0 14px 0;
            line-height: 1.4;
            flex: 1;
        }

        .module-card .module-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        /* Remove sits just left of Import (removeModule) */
        .module-card .module-footer .pack-remove { margin-left: auto; margin-right: var(--space-2, 8px); }

        /* Import buttons */
        .import-btn {
            background: var(--sys-accent, #546e7a);
            color: var(--sys-on-accent, #fff);
            border: none;
            padding: var(--space-2, 8px) 18px;
            border-radius: 5px;
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            cursor: pointer;
            transition: background 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .import-btn:hover { background: var(--sys-accent-hover, #37474f); }
        /* Solid fills below keep white text in BOTH modes — --sys-on-accent is
           dark in dark mode, which would be unreadable on them. */
        .import-btn:disabled { background: #bbb; color: #fff; cursor: not-allowed; }

        .import-btn.success {
            background: #2e7d32;
            color: #fff;
            cursor: pointer;
        }

        .import-btn.success:hover { background: #1b5e20; }

        .import-btn-lg {
            padding: 10px var(--space-6, 24px);
            font-size: var(--font-size-lg, 14px);
        }

        .record-count {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-faint, #999);
        }

        .error-text {
            font-size: var(--font-size-sm, 12px);
            color: #c62828;
            margin-top: var(--space-2, 8px);
        }

        .spinner-inline {
            display: inline-block;
            width: 14px;
            height: 14px;
            border: 2px solid rgba(255,255,255,0.3);
            border-top-color: currentColor; /* follows the button's text colour */
            border-radius: 50%;
            animation: spin 0.6s linear infinite;
        }

        @keyframes spin { to { transform: rotate(360deg); } }

        .check-icon {
            display: inline-block;
            width: 14px;
            height: 14px;
        }

        /* Bonus cross-module section */
        .bonus-section {
            display: none;
            margin-top: var(--space-2, 8px);
        }

        .bonus-card {
            background: var(--surface, #fff);
            border: 2px dashed #90a4ae;
            border-radius: var(--radius-xl, 10px);
            padding: var(--space-5, 20px) var(--space-6, 24px);
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.06));
        }

        .bonus-card .bonus-info h4 {
            margin: 0 0 var(--space-1, 4px) 0;
            font-size: var(--font-size-lg, 14px);
            color: var(--text, #333);
        }

        .bonus-card .bonus-info p {
            margin: 0;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            line-height: 1.4;
        }

        .bonus-card .bonus-info .bonus-detail {
            margin: var(--space-2, 8px) 0 0 0;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-faint, #999);
        }

        .virt-actions { display: flex; flex-direction: column; gap: var(--space-2, 8px); margin-left: var(--space-5, 20px); flex-shrink: 0; }
        .import-btn.virt-remove { background: transparent; color: #c62828; border: 1px solid #c62828; }
        .import-btn.virt-remove:hover { background: rgba(198, 40, 40, 0.08); }
        @media (max-width: 700px) { #virtSection .bonus-card { flex-direction: column; align-items: stretch; } .virt-actions { margin: 14px 0 0; } }

        /* ---- Dark mode overrides ----------------------------------------
           The amber warning band, the blue tip band and the red error text are
           meaning-carrying: hues kept, washes sunk, text lifted. */
        [data-theme-mode="dark"] .warning-card { background: #3a2e12; border-color: #5a4a1e; }
        [data-theme-mode="dark"] .warning-card svg { color: #fbbf24; }
        [data-theme-mode="dark"] .warning-card .warning-text { color: #fcd34d; }
        [data-theme-mode="dark"] .warning-card .warning-text strong { color: #ffb74d; }

        [data-theme-mode="dark"] .tip-card { background: #16293f; border-color: #2c4a6b; }
        [data-theme-mode="dark"] .tip-card svg { color: #60a5fa; }
        [data-theme-mode="dark"] .tip-card .tip-text { color: #93c5fd; }
        [data-theme-mode="dark"] .tip-card .tip-text strong { color: #bfdbfe; }

        [data-theme-mode="dark"] .import-btn:disabled { background: #4a505a; color: var(--text-faint, #999); }
        [data-theme-mode="dark"] .import-btn.success { background: #2e7d32; color: #fff; }
        [data-theme-mode="dark"] .import-btn.success:hover { background: #256428; }
        [data-theme-mode="dark"] .spinner-inline { border-color: rgba(0,0,0,0.2); border-top-color: currentColor; }
        [data-theme-mode="dark"] .error-text { color: var(--danger-text, #fca5a5); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="system" data-mobile-page="demo-data">
    <?php include '../includes/header.php'; ?>

    <div class="demo-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.demo.heading')); ?></h1>
            <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.demo.subtitle')); ?></p>
        </div></div>

        <div class="warning-card">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                <line x1="12" y1="9" x2="12" y2="13"></line>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <div class="warning-text">
                <strong><?php echo htmlspecialchars(t('system.demo.warning_strong')); ?></strong> <?php echo htmlspecialchars(t('system.demo.warning_text')); ?>
            </div>
        </div>

        <!-- Only shown when the installation holds demo data imported before the
             rows were tagged (#1297). It cannot be recognised, so a re-import
             would add a second copy rather than replace the first. -->
        <div class="warning-card" id="untaggedCard" style="display:none">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                <line x1="12" y1="9" x2="12" y2="13"></line>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <div class="warning-text">
                <strong><?php echo htmlspecialchars(t('system.demo.untagged_strong')); ?></strong> <?php echo htmlspecialchars(t('system.demo.untagged_text')); ?>
            </div>
        </div>

        <div class="tip-card">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="12" y1="16" x2="12" y2="12"></line>
                <line x1="12" y1="8" x2="12.01" y2="8"></line>
            </svg>
            <div class="tip-text">
                <?php echo htmlspecialchars(t('system.demo.tip_text_prefix')); ?> <strong><?php echo htmlspecialchars(t('system.demo.tip_assets')); ?></strong> <?php echo htmlspecialchars(t('system.demo.tip_text_and')); ?> <strong><?php echo htmlspecialchars(t('system.demo.tip_software')); ?></strong> <?php echo htmlspecialchars(t('system.demo.tip_text_suffix')); ?>
            </div>
        </div>

        <!-- Core -->
        <p class="section-label"><?php echo htmlspecialchars(t('system.demo.step1')); ?></p>
        <div class="core-card" id="core-card">
            <div class="core-info">
                <h3>Core Data</h3>
                <p>Analysts, departments, teams with roles and module access, ticket types, origins, and end users. All other modules depend on this.</p>
                <p class="core-detail">4 analysts, none admin (password: demo1234) &bull; 5 departments &bull; 2 teams with matching roles &amp; module access &bull; 15 end users &bull; 5 ticket types &bull; 4 origins</p>
            </div>
            <button class="import-btn import-btn-lg" id="btn-core" onclick="importModule('core', this)"><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
        </div>

        <!-- Modules -->
        <p class="section-label"><?php echo htmlspecialchars(t('system.demo.step2')); ?></p>
        <div class="module-grid" id="moduleGrid">
            <div class="module-card" data-module="tickets">
                <h4>Tickets</h4>
                <p class="module-desc">30 tickets with emails, notes, and audit history across multiple statuses and priorities.</p>
                <div class="module-footer">
                    <span class="record-count">~115 records</span>
                    <button class="import-btn" id="btn-tickets" onclick="importModule('tickets', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-tickets" style="display:none"></div>
            </div>

            <div class="module-card" data-module="problems">
                <h4>Problems</h4>
                <p class="module-desc">6 problems from New to Closed - with root causes, workarounds, a known error, notes and history - each linked to the incidents behind it. Import <strong>Core</strong> first; with the <strong>Tickets</strong> demo in place the incidents are linked too.</p>
                <div class="module-footer">
                    <span class="record-count">~31 records</span>
                    <button class="import-btn" id="btn-problems" onclick="importModule('problems', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-problems" style="display:none"></div>
            </div>

            <div class="module-card" data-module="major-incidents">
                <h4>Major incidents</h4>
                <p class="module-desc">3 major incidents on the demo tickets - one active now (the server room is overheating) with its roles, meeting link and running timeline, one resolved (email to customers delayed - the same story as the <strong>War Room</strong> demo&#39;s email delays room) and one stood down (network timeouts that turned out to be one floor). Import <strong>Core</strong> and <strong>Tickets</strong> first: every major incident sits on a ticket.</p>
                <div class="module-footer">
                    <span class="record-count">~30 records</span>
                    <button class="import-btn" id="btn-major-incidents" onclick="importModule('major-incidents', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-major-incidents" style="display:none"></div>
            </div>

            <div class="module-card" data-module="assets">
                <h4>Assets</h4>
                <p class="module-desc">10 assets (laptops, desktops, monitors) with types, statuses, and user assignments.</p>
                <div class="module-footer">
                    <span class="record-count">~24 records</span>
                    <button class="import-btn" id="btn-assets" onclick="importModule('assets', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-assets" style="display:none"></div>
            </div>

            <div class="module-card" data-module="consumables">
                <h4>Consumables</h4>
                <p class="module-desc">A stock room with four months of history: 15 items (toner, mice, keyboards, cables, batteries), four deliveries with order numbers, stock used on tickets and handed to people, two stock takes that found some missing, and a few items running low. Best imported after <strong>Core</strong>, <strong>Tickets</strong> and <strong>Contracts</strong>, so the stock goes to real demo people and tickets and comes from a demo supplier.</p>
                <div class="module-footer">
                    <span class="record-count">~42 records</span>
                    <button class="import-btn" id="btn-consumables" onclick="importModule('consumables', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-consumables" style="display:none"></div>
            </div>

            <div class="module-card" data-module="knowledge">
                <h4>Knowledge Base</h4>
                <p class="module-desc">5 articles covering VPN, Outlook, passwords, printing, and onboarding with tags.</p>
                <div class="module-footer">
                    <span class="record-count">~23 records</span>
                    <button class="import-btn" id="btn-knowledge" onclick="importModule('knowledge', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-knowledge" style="display:none"></div>
            </div>

            <div class="module-card" data-module="changes">
                <h4>Change Management</h4>
                <p class="module-desc">5 changes in Draft, Approved, In Progress, Completed, and Cancelled statuses.</p>
                <div class="module-footer">
                    <span class="record-count">~5 records</span>
                    <button class="import-btn" id="btn-changes" onclick="importModule('changes', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-changes" style="display:none"></div>
            </div>

            <div class="module-card" data-module="calendar">
                <h4>Calendar</h4>
                <p class="module-desc">3 categories and 8 events including maintenance windows, meetings, and releases.</p>
                <div class="module-footer">
                    <span class="record-count">~11 records</span>
                    <button class="import-btn" id="btn-calendar" onclick="importModule('calendar', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-calendar" style="display:none"></div>
            </div>

            <div class="module-card" data-module="checks">
                <h4>Morning Checks</h4>
                <p class="module-desc">6 checks with 30 days of results showing realistic OK, Warning, and Fail patterns.</p>
                <div class="module-footer">
                    <span class="record-count">~186 records</span>
                    <button class="import-btn" id="btn-checks" onclick="importModule('checks', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-checks" style="display:none"></div>
            </div>

            <div class="module-card" data-module="checklists">
                <h4>Checklists</h4>
                <p class="module-desc">5 checklist templates with 29 steps — onboarding, offboarding, server decommissioning, VPN troubleshooting and a firewall change — plus their categories and suggested roles.</p>
                <div class="module-footer">
                    <span class="record-count">~44 records</span>
                    <button class="import-btn" id="btn-checklists" onclick="importModule('checklists', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-checklists" style="display:none"></div>
            </div>

            <div class="module-card" data-module="contracts">
                <h4>Contracts</h4>
                <p class="module-desc">4 suppliers (one a courier, for the Logistics demo), 5 contacts, 3 contracts with SLA terms, plus lookup tables.</p>
                <div class="module-footer">
                    <span class="record-count">~25 records</span>
                    <button class="import-btn" id="btn-contracts" onclick="importModule('contracts', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-contracts" style="display:none"></div>
            </div>

            <div class="module-card" data-module="purchase-orders">
                <h4>Purchase orders</h4>
                <p class="module-desc">10 purchase orders, received and issued, in every status - two of them overdue - with their history, numbered in your own format. Import <strong>Core</strong> first. Six are issued to the <strong>Contracts</strong> demo's suppliers and are left out without it; one is linked to a demo ticket and laptop when <strong>Tickets</strong> and <strong>Assets</strong> are there.</p>
                <div class="module-footer">
                    <span class="record-count">~30 records</span>
                    <button class="import-btn" id="btn-purchase-orders" onclick="importModule('purchase-orders', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-purchase-orders" style="display:none"></div>
            </div>

            <div class="module-card" data-module="logistics">
                <h4>Logistics</h4>
                <p class="module-desc">A demo courier with an example tracking page, and 6 shipments in the states a team sees most - on the road, delivered but not yet received, a delivery exception, closed, a draft and a late delivery - with their history. Import <strong>Core</strong> first. The courier comes from the <strong>Contracts</strong> demo and the laptops and monitor from <strong>Assets</strong> - each is used when that demo is there.</p>
                <div class="module-footer">
                    <span class="record-count">~25 records</span>
                    <button class="import-btn" id="btn-logistics" onclick="importModule('logistics', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-logistics" style="display:none"></div>
            </div>

            <div class="module-card" data-module="news">
                <h4>News</h4>
                <p class="module-desc">8 stories for the portal, each with its own photo and colours: a pinned security change, an office move for one company, new starters, maintenance scheduled to go up in three days, a policy everyone must confirm (eight have, four have not), the newsletter, a phishing alert and a draft - with reads and confirmations by the demo people, and five topics. The photos are from Unsplash, free to use; each story credits its photographers. Import <strong>Core</strong> first.</p>
                <div class="module-footer">
                    <span class="record-count">~100 records</span>
                    <button class="import-btn" id="btn-news" onclick="importModule('news', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-news" style="display:none"></div>
            </div>

            <div class="module-card" data-module="domains">
                <h4>Domains</h4>
                <p class="module-desc">8 domains on the reserved .example ending, graded A to F, with 2 registrar accounts. Monitoring is off on them, so nothing is ever looked up.</p>
                <div class="module-footer">
                    <span class="record-count">~10 records</span>
                    <button class="import-btn" id="btn-domains" onclick="importModule('domains', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-domains" style="display:none"></div>
            </div>

            <div class="module-card" data-module="cost-centres">
                <h4>Cost Centres</h4>
                <p class="module-desc">24 cost centres (nominal codes) in the default company, two levels deep, with one retired. Includes 0010 and N1414 to show codes are kept as text.</p>
                <div class="module-footer">
                    <span class="record-count">~24 records</span>
                    <button class="import-btn" id="btn-cost-centres" onclick="importModule('cost-centres', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-cost-centres" style="display:none"></div>
            </div>

            <div class="module-card" data-module="access">
                <h4>Access</h4>
                <p class="module-desc">Four access services - a finance share, an HR system, remote access and design software (with no owner, so it shows <em>Needs an owner</em>) - with 13 members from requests, analysts, owners and the directory, someone who moved team and lost access, a change that failed, and a request to give access up waiting for its owner. Every group is <strong>By hand</strong>, so importing never touches a real Entra ID or Active Directory. Import <strong>Core</strong> first.</p>
                <div class="module-footer">
                    <span class="record-count">~32 records</span>
                    <button class="import-btn" id="btn-access" onclick="importModule('access', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-access" style="display:none"></div>
            </div>

            <div class="module-card" data-module="services">
                <h4>Service Status</h4>
                <p class="module-desc">5 services with 2 incidents showing resolved and monitoring states.</p>
                <div class="module-footer">
                    <span class="record-count">~11 records</span>
                    <button class="import-btn" id="btn-services" onclick="importModule('services', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-services" style="display:none"></div>
            </div>

            <div class="module-card" data-module="software">
                <h4>Software</h4>
                <p class="module-desc">20 applications with 13 licences &mdash; subscriptions, perpetual, expired, and bundled. Includes M365, Adobe CC, CrowdStrike, Citrix, and more.</p>
                <div class="module-footer">
                    <span class="record-count">~33 records</span>
                    <button class="import-btn" id="btn-software" onclick="importModule('software', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-software" style="display:none"></div>
            </div>

            <div class="module-card" data-module="forms">
                <h4>Forms</h4>
                <p class="module-desc">2 forms with fields: a New starter request on the portal (who is joining, mailbox, private mailbox, DMS and PMS access, equipment) that opens a Starters &amp; leavers case, and an Equipment Return form - with 6 completed submissions.</p>
                <div class="module-footer">
                    <span class="record-count">~26 records</span>
                    <button class="import-btn" id="btn-forms" onclick="importModule('forms', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-forms" style="display:none"></div>
            </div>

            <div class="module-card" data-module="tasks">
                <h4>Tasks and Projects</h4>
                <p class="module-desc">12 parent tasks across To Do, In Progress, Done with subtasks, due dates, and comments, and the tasks behind the Starters &amp; leavers demo cases - plus 9 projects covering every way of running one and every status: a staged office move (team, stakeholder map, scope, RACI, RAID, gates with checklists, budget, change control, benefits, reports), an Agile laptop refresh with sprints and an asset target, a mail migration in trouble, a closed project with its closure report and measured benefits, a proposal waiting for approval, a members-only project, one on hold and one cancelled - 72 project tasks with dependencies, estimates and 40 days of status history for the charts. Import Assets, Changes, Tickets, Contracts, Knowledge and CMDB first and the projects link to their records too.</p>
                <div class="module-footer">
                    <span class="record-count">~875 records</span>
                    <button class="import-btn" id="btn-tasks" onclick="importModule('tasks', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-tasks" style="display:none"></div>
            </div>

            <div class="module-card" data-module="starters">
                <h4>Starters &amp; leavers</h4>
                <p class="module-desc">4 templates (Legal starter, chosen by department; Standard starter; Role change; Leaver) whose steps only appear when the New starter request's answers call for them, and 9 cases at every stage: a starter next week with half the work done, one waiting for answers, one who started three days ago with a step overdue, a finished one, a cancelled one, a leaver whose last day was yesterday with a laptop still to recover, and a mover. Import Core, Assets, Checklists, Forms and Tasks first - the cases' steps live in Tasks and their answers in Forms. Re-import this after re-importing Tasks or Forms.</p>
                <div class="module-footer">
                    <span class="record-count">~60 records</span>
                    <button class="import-btn" id="btn-starters" onclick="importModule('starters', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-starters" style="display:none"></div>
            </div>

            <div class="module-card" data-module="process-mapper">
                <h4>Process Mapper</h4>
                <p class="module-desc">6 ITSM flowcharts (incident triage, onboarding, change approval, major incident, asset disposal, password reset) with auto-laid-out steps and connectors.</p>
                <div class="module-footer">
                    <span class="record-count">~125 records</span>
                    <button class="import-btn" id="btn-process-mapper" onclick="importModule('process-mapper', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-process-mapper" style="display:none"></div>
            </div>

            <div class="module-card" data-module="cmdb">
                <h4>CMDB</h4>
                <p class="module-desc">A small IT estate &mdash; 8 classes (Server, Database, Application, Service, Person, Team, Network Device, Endpoint) with ~50 properties (incl. coloured criticality / environment / tier dropdowns), 39 objects (8 people, 4 teams, 5 servers, 4 databases hierarchically parented, 6 apps, 6 services, 3 network devices, 3 endpoints), and ~30 relationships across 6 verbs (depends on, connects to, managed by, hosted on, uses identity from, monitors).</p>
                <div class="module-footer">
                    <span class="record-count">~310 records</span>
                    <button class="import-btn" id="btn-cmdb" onclick="importModule('cmdb', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-cmdb" style="display:none"></div>
            </div>

            <div class="module-card" data-module="lms">
                <h4>Learning (LMS)</h4>
                <p class="module-desc">2 authored courses &mdash; Cyber Security Essentials (with a 3-question quiz) and Service Desk Induction &mdash; with 6 lessons between them.</p>
                <div class="module-footer">
                    <span class="record-count">~26 records</span>
                    <button class="import-btn" id="btn-lms" onclick="importModule('lms', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-lms" style="display:none"></div>
            </div>

            <div class="module-card" data-module="workflow">
                <h4>Workflows</h4>
                <p class="module-desc">4 example automations: auto-acknowledge new tickets, flag "urgent" subjects, broadcast status-page incidents to chat, and log every binned ticket.</p>
                <div class="module-footer">
                    <span class="record-count">~4 records</span>
                    <button class="import-btn" id="btn-workflow" onclick="importModule('workflow', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-workflow" style="display:none"></div>
            </div>

            <div class="module-card" data-module="network-mapper">
                <h4>Network Mapper</h4>
                <p class="module-desc">A <em>Core Network Topology</em> diagram &mdash; firewall, core router and switch, five servers and three workstations &mdash; built from CMDB objects. <strong>Import CMDB first:</strong> every node points at a real configuration item, so without the CMDB demo this import is refused cleanly rather than half-built.</p>
                <div class="module-footer">
                    <span class="record-count">~26 records</span>
                    <button class="import-btn" id="btn-network-mapper" onclick="importModule('network-mapper', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-network-mapper" style="display:none"></div>
            </div>

            <div class="module-card" data-module="files">
                <h4>Files</h4>
                <p class="module-desc">Four folders - IT policies, network diagrams, suppliers and an office-move project - with 9 real documents (one with two versions), stored like any upload. The administrator has full control; Service Desk may download from three folders, and Suppliers is for the Escalation Team. Import <strong>Core</strong> first.</p>
                <div class="module-footer">
                    <span class="record-count">~26 records</span>
                    <button class="import-btn" id="btn-files" onclick="importModule('files', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-files" style="display:none"></div>
            </div>

            <div class="module-card" data-module="war-room">
                <h4>War Room</h4>
                <p class="module-desc">Two rooms: a major incident about email delays, from first call to resolved, with a pinned status update and reactions - and the planning for a network upgrade weekend. Team channels and direct messages are never seeded. Import <strong>Core</strong> first.</p>
                <div class="module-footer">
                    <span class="record-count">~26 records</span>
                    <button class="import-btn" id="btn-war-room" onclick="importModule('war-room', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                </div>
                <div class="error-text" id="err-war-room" style="display:none"></div>
            </div>
        </div>

        <!-- Bonus: cross-module linking (appears after both software + assets imported) -->
        <div class="bonus-section" id="bonusSection">
            <p class="section-label"><?php echo htmlspecialchars(t('system.demo.step3_cross')); ?></p>
            <div class="bonus-card" id="bonus-software-assets">
                <div class="bonus-info">
                    <h4>Software Installed on Assets</h4>
                    <p>Links software applications to computers, showing which apps are installed on each device. Requires both Software and Assets to be imported first.</p>
                    <p class="bonus-detail">~55 installation records across 6 computers &bull; Realistic version numbers and install paths</p>
                </div>
                <button class="import-btn" id="btn-software-assets" onclick="importModule('software-assets', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
            </div>
            <div class="error-text" id="err-software-assets" style="display:none"></div>
        </div>

        <!-- Dashboards: appears after tickets imported -->
        <div class="bonus-section" id="dashboardsSection">
            <p class="section-label"><?php echo htmlspecialchars(t('system.demo.step3_dashboards')); ?></p>
            <div class="bonus-card" id="bonus-dashboards">
                <div class="bonus-info">
                    <h4>Dashboard Widgets</h4>
                    <p>Pre-built dashboard widgets and per-analyst layouts for the ticket dashboard. Requires Tickets to be imported first.</p>
                    <p class="bonus-detail">15 widgets &bull; 3 analyst dashboards with varied layouts</p>
                </div>
                <button class="import-btn" id="btn-dashboards" onclick="importModule('dashboards', this)" disabled><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
            </div>
            <div class="error-text" id="err-dashboards" style="display:none"></div>
        </div>

        <!-- Virtualisation (GH #199, #201): code-driven, so its own endpoint and a Remove. Needs no Core. -->
        <div class="bonus-section" id="virtSection" style="display:block">
            <p class="section-label"><?php echo htmlspecialchars(t('system.demo.virt_label')); ?></p>
            <div class="bonus-card">
                <div class="bonus-info">
                    <h4><?php echo htmlspecialchars(t('system.demo.virt_title')); ?></h4>
                    <p><?php echo htmlspecialchars(t('system.demo.virt_desc')); ?></p>
                    <p class="bonus-detail"><?php echo htmlspecialchars(t('system.demo.virt_detail')); ?></p>
                    <p class="bonus-detail" id="virtCounts" style="display:none"></p>
                </div>
                <div class="virt-actions">
                    <button class="import-btn" id="btn-virt" onclick="virtDemo('import', this)"><?php echo htmlspecialchars(t('system.demo.import')); ?></button>
                    <button class="import-btn virt-remove" id="btn-virt-remove" onclick="virtDemo('remove', this)" style="display:none"><?php echo htmlspecialchars(t('system.demo.remove')); ?></button>
                </div>
            </div>
            <div class="error-text" id="err-virt" style="display:none"></div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>
        let coreImported = false;
        let importedModules = {};

        const checkSvg = '<svg class="check-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>';

        async function importModule(module, btn) {
            // Ask EVERY time, not only on a re-import. The confirmation used to be
            // skipped unless the button already showed success, which meant the
            // very first import - the one that changes an installation from having
            // no demo data to having it - was the only one that never asked. (#1297)
            const reimport = btn.classList.contains('success');
            const ok = await showConfirm({
                title: window.t(reimport ? 'system.demo.reimport_title' : 'system.demo.import_title'),
                message: window.t(reimport ? 'system.demo.reimport_confirm' : 'system.demo.import_confirm', { module: module }),
                okLabel: window.t('system.demo.import'),
                okClass: 'danger'
            });
            if (!ok) return;

            btn.disabled = true;
            const origHtml = btn.innerHTML;
            btn.innerHTML = '<span class="spinner-inline"></span> ' + window.t('system.demo.importing');

            const errEl = document.getElementById('err-' + module);
            if (errEl) { errEl.style.display = 'none'; errEl.textContent = ''; }

            try {
                const body = new FormData();
                body.append('module', module);

                const response = await fetch('../../api/system/import_demo_data.php', { method: 'POST', body: body });
                const data = await response.json();

                if (data.success) {
                    btn.className = btn.className.includes('import-btn-lg') ? 'import-btn import-btn-lg success' : 'import-btn success';
                    btn.innerHTML = checkSvg + ' ' + window.t('system.demo.imported_count', { total: data.total });
                    btn.disabled = false;
                    importedModules[module] = true;
                    showRemove(module);

                    if (module === 'core') {
                        coreImported = true;
                        enableModuleButtons();
                    }

                    checkBonusEligibility();
                } else {
                    if (errEl) { errEl.textContent = data.error; errEl.style.display = 'block'; }
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
            } catch (error) {
                if (errEl) { errEl.textContent = window.t('system.demo.connection_failed', { message: error.message }); errEl.style.display = 'block'; }
                btn.disabled = false;
                btn.innerHTML = origHtml;
            }
        }

        /**
         * Remove beside a pack's Import button, once it has demo data (not Core, which everything
         * hangs off; Virtualisation has its own). The server refuses - naming the pack - while
         * another pack's demo data still points at it (demoRemoveModule), so removing is how a
         * pack others depend on is refreshed: remove them, re-import it, re-import them.
         */
        function showRemove(module) {
            if (module === 'core' || document.getElementById('rm-' + module)) return;
            const imp = document.getElementById('btn-' + module);
            if (!imp) return;
            const rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'import-btn virt-remove pack-remove';
            rm.id = 'rm-' + module;
            rm.textContent = window.t('system.demo.remove');
            rm.addEventListener('click', function () { removeModule(module, rm); });
            imp.parentNode.insertBefore(rm, imp);
        }

        async function removeModule(module, rm) {
            const card = document.querySelector('.module-card[data-module="' + module + '"] h4');
            const name = card ? card.textContent.trim() : module;
            const ok = await showConfirm({
                title: window.t('system.demo.remove_title'),
                message: window.t('system.demo.pack_remove_confirm', { module: name }),
                okLabel: window.t('system.demo.remove'),
                okClass: 'danger'
            });
            if (!ok) return;
            const errEl = document.getElementById('err-' + module);
            if (errEl) { errEl.style.display = 'none'; errEl.textContent = ''; }
            rm.disabled = true;
            rm.textContent = window.t('system.demo.removing');
            try {
                const body = new FormData();
                body.append('module', module);
                body.append('action', 'remove');
                const data = await (await fetch('../../api/system/import_demo_data.php', { method: 'POST', body: body })).json();
                if (!data.success) {
                    if (errEl) { errEl.textContent = data.error; errEl.style.display = 'block'; }
                    rm.disabled = false;
                    rm.textContent = window.t('system.demo.remove');
                    return;
                }
                rm.remove();
                importedModules[module] = false;
                const imp = document.getElementById('btn-' + module);
                if (imp) {
                    imp.className = imp.className.includes('import-btn-lg') ? 'import-btn import-btn-lg' : 'import-btn';
                    imp.textContent = window.t('system.demo.import');
                    imp.disabled = !coreImported;
                    imp.title = window.t('system.demo.removed_count', { n: data.removed });
                }
            } catch (error) {
                if (errEl) { errEl.textContent = window.t('system.demo.connection_failed', { message: error.message }); errEl.style.display = 'block'; }
                rm.disabled = false;
                rm.textContent = window.t('system.demo.remove');
            }
        }

        function enableModuleButtons() {
            // Every importable module except Core and the bonus packs, straight from DEMO_MODULES
            // (includes/demo_data.php). This used to be a typed list, and a new card left off it
            // stayed greyed out for good - Access (Access-Module-Design), then Problems, Purchase
            // orders, Files and War Room (7.0.0). Now a new pack's card unlocks with Core by itself.
            const modules = <?php echo json_encode(array_values(array_diff(DEMO_MODULES, ['core'], DEMO_BONUS_MODULES))); ?>;
            modules.forEach(function(m) {
                const btn = document.getElementById('btn-' + m);
                if (btn && !btn.classList.contains('success')) {
                    btn.disabled = false;
                }
            });
        }

        function checkBonusEligibility() {
            if (importedModules['software'] && importedModules['assets']) {
                var section = document.getElementById('bonusSection');
                section.style.display = 'block';
                var btn = document.getElementById('btn-software-assets');
                if (btn && !btn.classList.contains('success')) {
                    btn.disabled = false;
                }
            }
            if (importedModules['tickets']) {
                var section = document.getElementById('dashboardsSection');
                section.style.display = 'block';
                var btn = document.getElementById('btn-dashboards');
                if (btn && !btn.classList.contains('success')) {
                    btn.disabled = false;
                }
            }
        }

        /* Virtualisation demo: its own endpoint (api/system/demo_virtualisation.php). */
        function virtShow(c) {
            const btn = document.getElementById('btn-virt');
            const rm = document.getElementById('btn-virt-remove');
            const counts = document.getElementById('virtCounts');
            const has = c && c.total > 0;
            btn.className = has ? 'import-btn success' : 'import-btn';
            btn.innerHTML = has ? checkSvg + ' ' + window.t('system.demo.already_imported') : window.t('system.demo.import');
            btn.disabled = false;
            rm.style.display = has ? '' : 'none';
            rm.disabled = false;
            rm.textContent = window.t('system.demo.remove');
            counts.style.display = has ? '' : 'none';
            if (has) counts.textContent = window.t('system.demo.virt_counts', { hyperv: c.hyperv_vms, proxmox: c.proxmox_vms, vcloud: c.vcloud_vms, vcenter: c.vcenter_vms, cis: c.cis, assets: c.assets });
        }

        async function virtDemo(action, btn) {
            const name = window.t('system.demo.virt_label');
            const reimport = action === 'import' && btn.classList.contains('success');
            const ok = await showConfirm(action === 'remove'
                ? { title: window.t('system.demo.remove_title'), message: window.t('system.demo.remove_confirm', { module: name }), okLabel: window.t('system.demo.remove'), okClass: 'danger' }
                : { title: window.t(reimport ? 'system.demo.reimport_title' : 'system.demo.import_title'),
                    message: window.t(reimport ? 'system.demo.reimport_confirm' : 'system.demo.import_confirm', { module: name }),
                    okLabel: window.t('system.demo.import'), okClass: 'danger' });
            if (!ok) return;
            const errEl = document.getElementById('err-virt');
            errEl.style.display = 'none';
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-inline"></span> ' + window.t(action === 'remove' ? 'system.demo.removing' : 'system.demo.importing');
            try {
                const body = new FormData();
                body.append('action', action);
                const data = await (await fetch('../../api/system/demo_virtualisation.php', { method: 'POST', body: body })).json();
                if (!data.success) { errEl.textContent = data.error; errEl.style.display = 'block'; }
                virtShow(data.counts || null);
                if (!data.success) virtLoad();
            } catch (error) {
                errEl.textContent = window.t('system.demo.connection_failed', { message: error.message });
                errEl.style.display = 'block';
                virtLoad();
            }
        }

        async function virtLoad() {
            try {
                const data = await (await fetch('../../api/system/demo_virtualisation.php')).json();
                if (data.success) virtShow(data.counts);
            } catch (e) { /* the Import button still works */ }
        }
        virtLoad();

        // On page load, check if core data and modules already exist
        (async function checkCoreStatus() {
            try {
                const response = await fetch('../../api/system/check_demo_core.php');
                const data = await response.json();
                if (data.exists) {
                    coreImported = true;
                    const btn = document.getElementById('btn-core');
                    btn.className = 'import-btn import-btn-lg success';
                    btn.innerHTML = checkSvg + ' ' + window.t('system.demo.already_imported');
                    enableModuleButtons();
                }
                if (data.untagged) {
                    const card = document.getElementById('untaggedCard');
                    if (card) card.style.display = '';
                }

                // Every module reports now, not just the five that used to be
                // listed here, and each reports a count of rows marked as demo
                // data rather than "this table has rows in it". (#1297)
                if (data.modules) {
                    Object.keys(data.modules).forEach(function (module) {
                        if (!data.modules[module] || module === 'core') return;
                        importedModules[module] = true;
                        const modBtn = document.getElementById('btn-' + module);
                        if (modBtn) {
                            modBtn.className = modBtn.className.includes('import-btn-lg')
                                ? 'import-btn import-btn-lg success' : 'import-btn success';
                            modBtn.innerHTML = checkSvg + ' ' + window.t('system.demo.already_imported');
                            // Module buttons stay locked until Core is in — don't
                            // unlock one just because it reports rows.
                            if (coreImported) modBtn.disabled = false;
                            showRemove(module);
                        }
                    });
                    checkBonusEligibility();
                }
            } catch (e) { /* ignore - user can still click Import */ }
        })();
    </script>
    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
