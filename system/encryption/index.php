<?php
/**
 * System - Encryption Key Management
 * Helps administrators generate and manage the AES-256-GCM encryption key
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
I18n::initFromSession();
Tz::init();

$current_page = 'encryption';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.encryption.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        /* System module accent (blue-grey). --on-accent is pinned too: in dark the
           accent is a LIGHT blue-grey, so text on it must go dark, not white. */
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }

        .main-container {
            flex: 1;
            background: var(--app-bg, #f5f7fa);
            overflow-y: auto;
        }

        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */

        /* Status card */
        .status-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
            margin-bottom: var(--space-6, 24px);
            border-left: 4px solid var(--border, #ccc);
        }

        .status-card.status-ok {
            border-left-color: #107c10;
        }

        .status-card.status-warning {
            border-left-color: #ca5010;
        }

        .status-card.status-missing {
            border-left-color: #d32f2f;
        }

        .status-header {
            display: flex;
            align-items: center;
            gap: var(--space-3, 12px);
            margin-bottom: var(--space-3, 12px);
        }

        .status-icon {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .status-icon.ok { background: #e8f5e9; color: #107c10; }
        .status-icon.warning { background: #fff3e0; color: #ca5010; }
        .status-icon.missing { background: #ffebee; color: #d32f2f; }

        .status-icon svg { width: 20px; height: 20px; }

        .status-title {
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
            color: var(--text, #333);
        }

        .status-detail {
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
            line-height: 1.6;
        }

        .status-detail code {
            background: var(--surface-hover, #f0f0f0);
            padding: 2px 6px;
            border-radius: 3px;
            font-size: var(--font-size-sm, 12px);
            font-family: 'Consolas', 'Courier New', monospace;
        }

        /* Action area */
        .action-area {
            margin-top: var(--space-4, 16px);
            display: flex;
            gap: var(--space-3, 12px);
            align-items: center;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: var(--space-2, 8px);
            padding: 10px var(--space-5, 20px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            border: none;
            cursor: pointer;
            transition: all 0.15s;
        }

        .btn svg { width: 16px; height: 16px; }

        .btn-primary {
            background: var(--sys-accent, #546e7a);
            color: var(--sys-on-accent, #fff);
        }

        /* Not --sys-accent-hover: its light value (#37474f) differs from #455a64,
           so the light hover is kept exactly; dark gets the token (see overrides). */
        .btn-primary:hover { background: #455a64; }

        .btn-danger {
            background: var(--surface, #fff);
            color: #d32f2f;
            border: 1px solid #d32f2f;
        }

        .btn-danger:hover { background: #ffebee; }

        .btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /* Info sections */
        .info-section {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
            margin-bottom: var(--space-6, 24px);
        }

        .info-section h3 {
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
            color: var(--text, #333);
            margin: 0 0 var(--space-4, 16px) 0;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--border-soft, #eee);
        }

        .info-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .info-list li {
            padding: var(--space-2, 8px) 0;
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #555);
            line-height: 1.5;
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }

        .info-list li svg {
            width: 16px;
            height: 16px;
            color: var(--sys-accent, #546e7a);
            flex-shrink: 0;
            margin-top: 2px;
        }

        .info-list li + li {
            border-top: 1px solid var(--border-soft, #f5f5f5);
        }

        /* Warning box */
        .warning-box {
            background: #fff8e1;
            border: 1px solid #ffe082;
            border-radius: var(--radius-md, 6px);
            padding: 14px var(--space-4, 16px);
            margin-top: var(--space-4, 16px);
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }

        .warning-box svg {
            width: 18px;
            height: 18px;
            color: #f9a825;
            flex-shrink: 0;
            margin-top: 1px;
        }

        .warning-box p {
            margin: 0;
            font-size: var(--font-size-md, 13px);
            color: #6d4c00;
            line-height: 1.5;
        }

        /* Encrypted items grid */
        .encrypted-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: var(--space-3, 12px);
        }

        .encrypted-group h4 {
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--sys-accent, #546e7a);
            margin: 0 0 var(--space-2, 8px) 0;
        }

        .encrypted-group ul {
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .encrypted-group ul li {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #666);
            padding: var(--space-1, 4px) 0;
            font-family: 'Consolas', 'Courier New', monospace;
        }

        .encrypted-group ul li::before {
            content: '';
            display: inline-block;
            width: 6px;
            height: 6px;
            background: var(--sys-accent, #546e7a);
            border-radius: 50%;
            margin-right: var(--space-2, 8px);
            vertical-align: middle;
        }

        /* Loading */
        .loading-spinner {
            text-align: center;
            padding: 40px;
            color: var(--text-dim, #888);
            font-size: var(--font-size-md, 13px);
        }

        /* ---- Dark mode ----
           The status border-left colours (green / orange / red) and the danger
           button's red are DATA — they stay identical in both modes. What changes
           below is only the pale washes behind them, which would otherwise glow. */
        [data-theme-mode="dark"] .status-icon.ok      { background: #16331f; color: #86efac; }
        [data-theme-mode="dark"] .status-icon.warning { background: #3a2e12; color: #fcd34d; }
        [data-theme-mode="dark"] .status-icon.missing { background: #3a1a1d; color: #fca5a5; }

        [data-theme-mode="dark"] .warning-box     { background: #3a2e12; border-color: #5a4a1e; }
        [data-theme-mode="dark"] .warning-box p   { color: #fcd34d; }
        [data-theme-mode="dark"] .warning-box svg { color: #fbbf24; }

        [data-theme-mode="dark"] .btn-danger        { color: #fca5a5; border-color: #fca5a5; }
        [data-theme-mode="dark"] .btn-danger:hover  { background: #3a1a1d; }

        /* Accent is light in dark mode, so the hover must go lighter still. */
        [data-theme-mode="dark"] .btn-primary:hover { background: var(--sys-accent-hover, #455a64); }
        /* The header is taller than the 48px inbox.css assumes (calc(100vh - 48px)), which put the
           bottom of this page below the window. As the tickets inbox does: the body is a column,
           the header takes its real height and the page fills the rest. Block, not flex, so the
           bottom padding scrolls into view. Desktop only;
           mobile.css has its own layout. */
        @media (min-width: 769px) {
            body { display: flex; flex-direction: column; }
            body > .header { flex-shrink: 0; }
            body > .main-container { display: block; height: auto; flex: 1 1 auto; min-height: 0; }
        }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="system" data-mobile-page="encryption">
    <?php include '../includes/header.php'; ?>

    <div class="main-container">
        <div class="encryption-container sys-page">
            <div class="sys-page-head"><div>
                <h1 class="sys-title"><?php echo htmlspecialchars(t('system.encryption.title')); ?></h1>
                <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.encryption.subtitle')); ?></p>
            </div></div>

            <div id="loading" class="loading-spinner"><?php echo htmlspecialchars(t('system.encryption.checking')); ?></div>

            <div id="content" style="display: none;">
                <!-- Status card - populated by JS -->
                <div id="statusCard" class="status-card"></div>

                <!-- Instructions -->
                <div class="info-section">
                    <h3><?php echo htmlspecialchars(t('system.encryption.how_heading')); ?></h3>
                    <ul class="info-list">
                        <li>
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
                            <?php echo t('system.encryption.how_point1', ['strong' => '<strong>' . htmlspecialchars(t('system.encryption.how_point1_strong')) . '</strong>']); ?>
                        </li>
                        <li>
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"></path></svg>
                            <?php echo t('system.encryption.how_point2', ['strong' => '<strong>' . htmlspecialchars(t('system.encryption.how_point2_strong')) . '</strong>']); ?>
                        </li>
                        <li>
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
                            <?php echo htmlspecialchars(t('system.encryption.how_point3')); ?> <code id="keyPathDisplay"><?php require_once $path_prefix . 'includes/encryption.php'; echo htmlspecialchars(ENCRYPTION_KEY_PATH); ?></code>
                        </li>
                        <li>
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                            <?php echo t('system.encryption.how_point4', ['enc' => '<code>ENC:</code>']); ?>
                        </li>
                    </ul>

                    <div class="warning-box">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                        <p><strong><?php echo htmlspecialchars(t('system.encryption.backup_strong')); ?></strong> <?php echo htmlspecialchars(t('system.encryption.backup_text')); ?></p>
                    </div>
                </div>

                <!-- What's encrypted -->
                <div class="info-section">
                    <h3><?php echo htmlspecialchars(t('system.encryption.whats_heading')); ?></h3>
                    <div class="encrypted-grid">
                        <div class="encrypted-group">
                            <h4><?php echo htmlspecialchars(t('system.encryption.group_settings')); ?></h4>
                            <ul>
                                <li>vcenter_server</li>
                                <li>vcenter_user</li>
                                <li>vcenter_password</li>
                                <li>knowledge_ai_api_key</li>
                                <li>knowledge_openai_api_key</li>
                            </ul>
                        </div>
                        <div class="encrypted-group">
                            <h4><?php echo htmlspecialchars(t('system.encryption.group_mailbox')); ?></h4>
                            <ul>
                                <li>azure_tenant_id</li>
                                <li>azure_client_id</li>
                                <li>azure_client_secret</li>
                                <li>oauth_redirect_uri</li>
                                <li>imap_server</li>
                                <li>target_mailbox</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>
    let encryptionStatus = {};

    async function checkStatus() {
        try {
            const resp = await fetch('<?php echo $path_prefix; ?>api/system/check_encryption.php');
            const data = await resp.json();
            if (data.success) {
                encryptionStatus = data;
                renderStatus(data);
            } else {
                showError(data.error);
            }
        } catch (e) {
            showError(window.t('system.encryption.check_failed'));
        }
    }

    function renderStatus(data) {
        document.getElementById('loading').style.display = 'none';
        document.getElementById('content').style.display = 'block';

        const card = document.getElementById('statusCard');

        if (data.key_exists && data.key_valid) {
            card.className = 'status-card status-ok';
            card.innerHTML = `
                <div class="status-header">
                    <div class="status-icon ok">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                    </div>
                    <span class="status-title">${window.t('system.encryption.status_ok_title')}</span>
                </div>
                <div class="status-detail">
                    ${window.t('system.encryption.status_ok_detail', { path: '<code>' + escapeHtml(data.key_path) + '</code>' })}
                </div>
            `;
        } else if (data.key_exists && !data.key_valid) {
            card.className = 'status-card status-warning';
            card.innerHTML = `
                <div class="status-header">
                    <div class="status-icon warning">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                    </div>
                    <span class="status-title">${window.t('system.encryption.status_invalid_title')}</span>
                </div>
                <div class="status-detail">
                    ${window.t('system.encryption.status_invalid_detail', { path: '<code>' + escapeHtml(data.key_path) + '</code>' })}
                </div>
                <div class="action-area">
                    <button class="btn btn-primary" onclick="generateKey(true)">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
                        ${window.t('system.encryption.generate_valid')}
                    </button>
                </div>
            `;
        } else {
            card.className = 'status-card status-missing';
            card.innerHTML = `
                <div class="status-header">
                    <div class="status-icon missing">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>
                    </div>
                    <span class="status-title">${window.t('system.encryption.status_missing_title')}</span>
                </div>
                <div class="status-detail">
                    ${window.t('system.encryption.status_missing_detail', { path: '<code>' + escapeHtml(data.key_path) + '</code>' })}
                </div>
                <div class="action-area">
                    <button class="btn btn-primary" onclick="generateKey(false)" id="generateBtn">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
                        ${window.t('system.encryption.generate')}
                    </button>
                </div>
            `;
        }
    }

    async function generateKey(overwrite) {
        const btn = event.target.closest('.btn');
        const origText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span>' + window.t('system.encryption.generating') + '</span>';

        try {
            const resp = await fetch('<?php echo $path_prefix; ?>api/system/generate_encryption_key.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ overwrite: overwrite })
            });
            const data = await resp.json();
            if (data.success) {
                checkStatus(); // Refresh the page status
            } else {
                showToast(window.t('system.encryption.error', { error: data.error }), 'error');
                btn.disabled = false;
                btn.innerHTML = origText;
            }
        } catch (e) {
            showToast(window.t('system.encryption.generate_failed'), 'error');
            btn.disabled = false;
            btn.innerHTML = origText;
        }
    }

    function showError(msg) {
        document.getElementById('loading').innerHTML = escapeHtml(window.t('system.encryption.error_prefix', { message: msg }));
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // Init
    checkStatus();
    </script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
