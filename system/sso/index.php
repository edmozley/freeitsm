<?php
/**
 * System - Single Sign-On (SSO / OIDC)
 * Configure OpenID Connect identity providers + global SSO switches.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

require_once '../../includes/functions.php';
require_once '../../includes/theme.php';
require_once '../../includes/tenancy.php';

$current_page = 'sso';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];

// On a multi-tenant install a provider can be owned by a client company.
$ssoTenants = [];
$ssoMultiTenant = false;
try {
    $ssoAdminConn = connectToDatabase();
    $ssoMultiTenant = isMultiTenant($ssoAdminConn);
    if ($ssoMultiTenant) {
        $ssoTenants = $ssoAdminConn->query("SELECT id, name FROM tenants WHERE is_active = 1 ORDER BY is_default DESC, name")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) { $ssoTenants = []; $ssoMultiTenant = false; }
// The teams a group can be mapped to (3.5.0).
$ssoTeams = [];
try { $ssoTeams = $ssoAdminConn->query("SELECT id, name, is_active FROM teams ORDER BY name")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $ssoTeams = []; }
$ssoColspan = $ssoMultiTenant ? 8 : 7; // providers table column count (Company col only at N>1; Type always)

// The redirect URI the admin must register in their IdP. Built from the
// deployment's BASE_URL so it's correct whatever path the app is served at.
$scheme = requestScheme();
$redirectUri = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL . 'api/auth/oidc_callback.php';
// Where each sign-out asks the provider to send people back. 🔴 Must stay the
// same as auth/analyst_logout.php and self-service/logout.php build them:
// Keycloak and Okta refuse any address not registered exactly, and the portal
// one was missing from the setup guide, so portal sign-out failed there.
$signoutAnalystUri = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL;
$signoutPortalUri  = $signoutAnalystUri . 'self-service/login.php';
// GH #561: who "Allow local login = off" still lets in, shown beside the switch.
require_once '../../includes/local_login_recovery.php';
$localAdminCount = isset($ssoAdminConn) ? localLoginAdminCount($ssoAdminConn) : null;
$breakGlassUrl   = $signoutAnalystUri . 'login?local=1';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.sso.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        /* System module accent (blue-grey) — pin the generic --accent to it. */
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
        .sso-container { height: calc(100vh - 48px); overflow-y: auto; }

        .settings-card { background: var(--surface, #fff); border-radius: var(--radius-lg, 8px); padding: var(--space-6, 24px); box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08)); margin-bottom: var(--space-6, 24px); }
        .settings-card h3 { font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--text, #333); margin: 0 0 var(--space-1, 4px) 0; }
        .settings-card .card-desc { font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); margin: 0 0 var(--space-5, 20px) 0; line-height: 1.5; }

        /* Shown when the switches could not be read. Uses the real danger tokens —
           var(--danger) alone does not exist in theme.css, only --danger-bg/-text/-border. */
        .load-error { display: flex; align-items: center; flex-wrap: wrap; gap: 6px 10px; margin: 0 0 18px;
                      padding: 11px 14px; border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); line-height: 1.5;
                      background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b);
                      border: 1px solid var(--danger-border, #f0c2c2); }
        .load-error[hidden] { display: none; }
        .load-error strong { font-weight: 600; }
        .load-error span { flex: 1; min-width: 220px; }
        .load-error .btn { padding: 5px var(--space-3, 12px); font-size: var(--font-size-sm, 12px); border-radius: 5px; cursor: pointer;
                           background: var(--surface, #fff); color: var(--danger-text, #991b1b);
                           border: 1px solid var(--danger-border, #f0c2c2); }

        .setting-row { display: flex; align-items: center; gap: var(--space-4, 16px); margin-bottom: var(--space-4, 16px); }
        .setting-row:last-child { margin-bottom: 0; }
        .switch input:disabled + .slider { opacity: .5; cursor: not-allowed; }
        .setting-label { flex: 1; font-size: var(--font-size-md, 13px); color: var(--text-muted, #555); }
        .setting-label strong { display: block; color: var(--text, #333); margin-bottom: 2px; }
        /* GH #561: how to get back in, shown while Allow local login is off. */
        .local-off-note { margin: -6px 0 var(--space-4, 16px); padding: 10px var(--space-3, 12px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-md, 13px);
                          background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); border: 1px solid var(--warning-border, #f0d9a8); }
        .local-off-note.none { background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); border-color: var(--danger-border, #f0c2c2); }
        .local-off-note code { word-break: break-all; }

        /* Toggle switch */
        .switch { position: relative; display: inline-block; width: 44px; height: 24px; flex: none; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .switch .slider { position: absolute; cursor: pointer; inset: 0; background: #ccc; border-radius: 24px; transition: .2s; }
        .switch .slider:before { content: ""; position: absolute; height: 18px; width: 18px; left: 3px; bottom: 3px; background: #fff; border-radius: 50%; transition: .2s; }
        .switch input:checked + .slider { background: var(--sys-accent, #546e7a); }
        .switch input:checked + .slider:before { transform: translateX(20px); }

        .btn { display: inline-flex; align-items: center; gap: var(--space-2, 8px); padding: 10px var(--space-5, 20px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; transition: all 0.15s; }
        .btn-primary { background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); }
        .btn-primary:hover { background: #455a64; }
        .btn-secondary { background: var(--sys-accent-soft, #eceff1); color: #455a64; }
        .btn-secondary:hover { background: #cfd8dc; }
        .btn-test { background: var(--surface, #fff); color: var(--sys-accent, #546e7a); border: 1px solid #cfd8dc; }
        .btn-test:hover { background: #f5f7fa; }
        .btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .save-area { margin-top: var(--space-6, 24px); }

        .info-note { background: #f5f7fa; border: 1px solid var(--border, #e0e0e0); border-radius: var(--radius-md, 6px); padding: 14px var(--space-4, 16px); font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); line-height: 1.6; }
        .info-note strong { color: var(--text, #333); }
        /* The URI on its own line with Copy underneath and on the left, so all
           three cards on this page put their button in the same place. Side by
           side, Copy was flung to the far right by the `flex: 1` on the code
           box — which looked deliberate on a wide screen and arbitrary next to
           the other two cards.
           ⚠️ `min-width: 0` on the code element is load-bearing: it is a flex
           item that scrolls its own overflow, and without it a long URI refuses
           to shrink and pushes the card sideways. */
        .redirect-uri-box { display: flex; flex-direction: column; align-items: flex-start; gap: 10px; margin-top: 10px; }
        .signout-heading { margin: 22px 0 var(--space-1, 4px); font-size: var(--font-size-lg, 14px); color: var(--text, #333); }
        .signout-label { font-size: var(--font-size-sm, 12px); font-weight: 600; color: var(--text-dim, #666); margin-bottom: -4px; }
        .redirect-uri-box code { align-self: stretch; min-width: 0; background: var(--surface, #fff); border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px); padding: var(--space-2, 8px) 10px; font-size: var(--font-size-sm, 12px); color: var(--text, #333); overflow-x: auto; white-space: nowrap; }

        /* Providers table */
        /* Stacked, not two-up: the button belongs under its own description and
           left-aligned with every other button on the page. `align-items:
           flex-start` keeps it hugging its text instead of stretching to the
           card's full width. */
        .providers-head { display: flex; flex-direction: column; align-items: flex-start; gap: var(--space-3, 12px); margin-bottom: var(--space-4, 16px); }
        .add-btn { display: inline-flex; align-items: center; gap: 6px; padding: var(--space-2, 8px) var(--space-4, 16px); background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); border: none; border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; cursor: pointer; }
        .add-btn:hover { background: #455a64; }
        table.providers { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        table.providers th { text-align: left; color: var(--text-dim, #888); font-weight: 600; font-size: var(--font-size-sm, 12px); padding: var(--space-2, 8px) 10px; border-bottom: 1px solid var(--border-soft, #eee); }
        table.providers td { padding: 10px; border-bottom: 1px solid var(--border-soft, #f2f2f2); color: var(--text, #444); vertical-align: middle; }
        table.providers tr:last-child td { border-bottom: none; }
        .issuer-cell { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .status-badge { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: var(--font-size-xs, 11px); font-weight: 600; }
        .status-badge.on { background: #e8f5e9; color: #2e7d32; }
        .status-badge.off { background: #f0f0f0; color: #999; }
        .badge-jit { display: inline-block; padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); background: #e3f2fd; color: #1565c0; }
        .badge-sync { display: inline-block; padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 500; }
        .badge-sync.always { background: #e0f2fe; color: #0369a1; }
        .badge-sync.initial { background: #fef3c7; color: #b45309; }
        .badge-sync.never { background: #f3f4f6; color: #6b7280; }
        /* Row actions are ICONS, matching System → Integrations and the rest of
           the settings screens. Three words per row ("Configure Delete") read as
           prose competing with the data; three small glyphs read as controls.
           ⚠️ Icon-only means the accessible name has to come from somewhere, so
           every one carries BOTH `title` (the hover tooltip) and `aria-label`
           (what a screen reader announces) — an icon button with neither is a
           button that says nothing at all. */
        .table-action-btn { background: none; border: none; cursor: pointer; color: #607d8b; padding: 5px; font-size: var(--font-size-md, 13px); border-radius: var(--radius-sm, 4px);
            display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
        .table-action-btn svg { width: 16px; height: 16px; display: block; }
        .table-action-btn:hover { background: var(--sys-accent-soft, #eceff1); color: var(--accent, #0078d4); }
        .table-action-btn.danger:hover { background: #ffebee; color: #c62828; }
        .empty-row td { text-align: center; color: var(--text-faint, #aaa); padding: var(--space-6, 24px); font-style: italic; }

        /* Modal — namespaced (sso-) so it doesn't inherit inbox.css's global .modal
           framework, whose .modal rule sets opacity:0/visibility:hidden by default. */
        .sso-modal-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.45); z-index: 2100; align-items: center; justify-content: center; }
        .sso-modal-overlay.open { display: flex; }
        /* The title and the buttons stay put; only the middle scrolls.
           `max-height: 90vh; overflow-y: auto` on the BOX scrolls the whole
           thing, header and footer included — so on a long form (CardDAV, or
           LDAP before it moved to provider.php) you lose both the title telling
           you what you are editing and the Save button.

           🔑 This is the same flex-column shape provider.php already uses one
           file over, and the same fix as the app-wide `.modal-content` — the
           header and footer are rigid flex items, and the body takes the slack
           with `min-height: 0` so it is allowed to shrink below its content and
           scroll. `overflow: hidden` on the box keeps the corners clean. */
        /* 3.5.0: near full-screen - a provider has a lot to set (Ed). The box,
           head, body and foot are the shared .sys-modal (system-page.css, xl
           width); only the fixed full height is this page's own. */
        .sso-modal { height: 90vh; }
        .sso-tabs { display: flex; gap: var(--space-1, 4px); padding: 0 var(--space-6, 24px); border-bottom: 1px solid var(--border-soft, #eee); flex: 0 0 auto; overflow-x: auto; }
        .sso-tabs button { background: none; border: 0; border-bottom: 2px solid transparent; padding: var(--space-3, 12px) 14px; cursor: pointer; font-size: var(--font-size-lg, 14px); color: var(--text-muted, #666); white-space: nowrap; }
        .sso-tabs button.active { color: var(--accent, #0078d4); border-bottom-color: var(--accent, #0078d4); font-weight: 600; }
        .sso-tab-intro { margin: 0 0 var(--space-3, 12px); font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        .sso-guide-link { display: flex; flex-wrap: wrap; gap: var(--space-1, 4px) 10px; align-items: baseline; margin: 0 0 18px; padding: 10px var(--space-3, 12px); border-radius: var(--radius-md, 6px);
                          background: var(--info-bg, #e0f2fe); border: 1px solid var(--info-border, #b9def5); font-size: var(--font-size-md, 13px); }
        .sso-guide-link a { font-weight: 600; color: var(--info-text, #075985); text-decoration: none; }
        .sso-guide-link a:hover { text-decoration: underline; }
        .sso-guide-link span { color: var(--info-text, #075985); opacity: .85; }
        .sso-map { width: 100%; border-collapse: collapse; }
        .sso-map th { text-align: left; font-size: var(--font-size-sm, 12px); font-weight: 600; color: var(--text-muted, #666); padding: var(--space-1, 4px) 6px; }
        .sso-map td { padding: var(--space-1, 4px) 6px; vertical-align: top; }
        .sso-map td:last-child { width: 1%; }
        .sso-map input, .sso-map select { width: 100%; box-sizing: border-box; }
        .sso-group-warn { font-size: var(--font-size-sm, 12px); color: var(--warning-text, #92400e); margin-top: var(--space-1, 4px); }
        .sso-group-warn:empty { display: none; }
        .sso-group-picker select, .sso-group-picker input { width: 100%; box-sizing: border-box; }
        /* The four attribute mappings sit two-up; they collapse to one column on narrow screens. */
        /* Encryption + port share a row: the select flexes, the port stays narrow.
           Needed because .form-field select is width:100%, which would otherwise
           squash the port box to nothing. */
        .enc-row { display: flex; gap: 10px; align-items: center; }
        .enc-row select { flex: 1 1 auto; }
        .enc-row input[type=number] { flex: 0 0 110px; width: 110px; }
        .ldap-attr-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; }
        .ldap-attr-grid .hint { display: block; margin-bottom: 2px; }
        .proto-badge { display: inline-block; padding: 1px 7px; border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 600; background: var(--surface-alt, #eef1f4); color: var(--text-muted, #667); }
        .form-field { margin-bottom: var(--space-4, 16px); }
        .form-field label { display: block; font-size: var(--font-size-md, 13px); font-weight: 600; color: var(--text, #444); margin-bottom: var(--space-1, 4px); }
        .form-field .hint { font-size: var(--font-size-sm, 12px); color: var(--text-faint, #999); font-weight: 400; margin-bottom: 6px; }
        .form-field input[type=text], .form-field input[type=password], .form-field input[type=number], .form-field select { width: 100%; padding: 9px 11px; border: 1px solid var(--border, #ddd); border-radius: 5px; font-size: var(--font-size-md, 13px); font-family: inherit; box-sizing: border-box; background: var(--surface, #fff); color: var(--text, #333); }
        .form-field input:focus, .form-field select:focus { outline: none; border-color: var(--sys-accent, #546e7a); }
        .issuer-row { display: flex; gap: var(--space-2, 8px); }
        .issuer-row input { flex: 1; }
        .checkbox-field { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 14px; }
        .checkbox-field input { margin-top: 3px; }
        .checkbox-field .cb-label { font-size: var(--font-size-md, 13px); color: var(--text, #444); }
        .checkbox-field .cb-label strong { display: block; }
        .checkbox-field .cb-label span { color: var(--text-faint, #999); font-size: var(--font-size-sm, 12px); }
        .test-result { margin-top: 6px; font-size: var(--font-size-sm, 12px); padding: var(--space-2, 8px) 10px; border-radius: 5px; display: none; }
        .test-result.ok { display: block; background: #e8f5e9; color: #2e7d32; }
        .test-result.err { display: block; background: #ffebee; color: #c62828; }
        /* The safety brake is a REFUSAL, not a failure — amber, not red. Nothing
           is broken; we declined to act on something that looked wrong. */
        .test-result.warn { display: block; background: #fff4ce; color: #6b5900; white-space: pre-wrap; }
        .test-result.ok, .test-result.err { white-space: pre-wrap; }

        /* Recent sync runs */
        table.sync-runs { width: 100%; border-collapse: collapse; font-size: var(--font-size-sm, 12px); margin-top: var(--space-1, 4px); }
        table.sync-runs th { text-align: left; padding: 5px var(--space-2, 8px); color: var(--text-dim, #888); font-weight: 600; border-bottom: 1px solid var(--border-soft, #eee); white-space: nowrap; }
        table.sync-runs td { padding: 5px var(--space-2, 8px); border-bottom: 1px solid var(--border-soft, #f4f4f4); color: var(--text, #444); white-space: nowrap; }
        .sync-pill { display: inline-block; padding: 1px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 600; }
        .sync-pill.ok { background: #e8f5e9; color: #2e7d32; }
        .sync-pill.stopped { background: #fff4ce; color: #6b5900; }
        .sync-pill.bad, .sync-pill.err { background: #ffebee; color: #c62828; }
        td.sync-msg { white-space: normal; color: var(--text-muted, #666); font-size: var(--font-size-xs, 11px); padding-bottom: 10px; }
        .jit-off { color: #bbb; }
        .tenant-global { color: var(--text-faint, #999); }

        /* ---------- Dark mode overrides ----------
           Light values above are deliberately unchanged; these only apply in dark. */
        [data-theme-mode="dark"] .switch .slider { background: #4a5058; }
        [data-theme-mode="dark"] .btn-primary:hover { background: var(--sys-accent-hover, #455a64); }
        [data-theme-mode="dark"] .btn-secondary { color: #cfd8dc; }
        [data-theme-mode="dark"] .btn-secondary:hover { background: #37474f; }
        [data-theme-mode="dark"] .btn-test { border-color: #455a64; }
        [data-theme-mode="dark"] .btn-test:hover { background: #2a3039; }
        [data-theme-mode="dark"] .info-note { background: #20242b; }
        [data-theme-mode="dark"] .add-btn:hover { background: var(--sys-accent-hover, #455a64); }
        [data-theme-mode="dark"] .status-badge.on { background: #16331f; color: #86efac; }
        [data-theme-mode="dark"] .status-badge.off { background: #2a3039; color: #8b95a3; }
        [data-theme-mode="dark"] .badge-jit { background: #14324a; color: #7fc4f5; }
        [data-theme-mode="dark"] .badge-sync.always { background: #0c2d48; color: #7dd3fc; }
        [data-theme-mode="dark"] .badge-sync.initial { background: #3b2a0c; color: #fde68a; }
        [data-theme-mode="dark"] .badge-sync.never { background: #262930; color: #9ca3af; }
        [data-theme-mode="dark"] .jit-off { color: #6b7280; }
        [data-theme-mode="dark"] .table-action-btn { color: #90a4ae; }
        [data-theme-mode="dark"] .table-action-btn.danger:hover { background: #3a1a1d; color: #fca5a5; }
        [data-theme-mode="dark"] .test-result.ok { background: #16331f; color: #86efac; }
        [data-theme-mode="dark"] .test-result.err { background: #3a1a1d; color: #fca5a5; }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=222">
</head>
<body data-mobile-module="system" data-mobile-page="sso">
    <?php include '../includes/header.php'; ?>

    <div class="sso-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.sso.title')); ?></h1>
            <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.sso.subtitle')); ?></p>
        </div></div>

        <!-- Global switches -->
        <div class="settings-card">
            <h3 id="global"><?php echo htmlspecialchars(t('system.sso.global_heading')); ?></h3>
            <p class="card-desc"><?php echo htmlspecialchars(t('system.sso.global_desc')); ?></p>
            <div class="load-error" id="globalLoadError" hidden>
                <strong><?php echo htmlspecialchars(t('system.sso.global_load_failed')); ?></strong>
                <span><?php echo htmlspecialchars(t('system.sso.global_load_failed_desc')); ?></span>
                <button type="button" class="btn" id="retryGlobalBtn"><?php echo htmlspecialchars(t('system.sso.retry')); ?></button>
            </div>
            <div class="setting-row">
                <div class="setting-label">
                    <strong><?php echo htmlspecialchars(t('system.sso.enable_sso')); ?></strong>
                    <?php echo htmlspecialchars(t('system.sso.enable_sso_desc')); ?>
                </div>
                <label class="switch"><input type="checkbox" id="ssoEnabled"><span class="slider"></span></label>
            </div>
            <div class="setting-row">
                <div class="setting-label">
                    <strong><?php echo htmlspecialchars(t('system.sso.allow_local')); ?></strong>
                    <?php echo htmlspecialchars(t('system.sso.allow_local_desc')); ?>
                </div>
                <label class="switch"><input type="checkbox" id="localLoginEnabled"><span class="slider"></span></label>
            </div>
            <?php /* GH #561: switching this off hid the only way back in that the screen mentioned. */ ?>
            <div class="local-off-note<?php echo $localAdminCount === 0 ? ' none' : ''; ?>" id="localOffNote" hidden>
                <?php echo htmlspecialchars(t('system.sso.local_off_note')); ?>
                <code><?php echo htmlspecialchars($breakGlassUrl); ?></code><br>
                <?php if ($localAdminCount === 0): ?>
                    <strong><?php echo htmlspecialchars(t('system.sso.local_off_none')); ?></strong>
                <?php elseif ($localAdminCount !== null): ?>
                    <?php echo htmlspecialchars(t('system.sso.local_off_count', ['n' => $localAdminCount])); ?>
                <?php endif; ?>
            </div>
            <div class="setting-row">
                <div class="setting-label">
                    <strong><?php echo htmlspecialchars(t('system.sso.route_pilot')); ?></strong>
                    <?php echo htmlspecialchars(t('system.sso.route_pilot_desc')); ?>
                </div>
                <label class="switch"><input type="checkbox" id="routePilotByEmail"><span class="slider"></span></label>
            </div>
            <div class="save-area"><button class="btn btn-primary" id="saveGlobalBtn"><?php echo htmlspecialchars(t('system.sso.save')); ?></button></div>
        </div>

        <!-- Redirect URI -->
        <div class="settings-card">
            <h3 id="redirect"><?php echo htmlspecialchars(t('system.sso.redirect_heading')); ?></h3>
            <p class="card-desc"><?php echo htmlspecialchars(t('system.sso.redirect_desc')); ?></p>
            <div class="redirect-uri-box">
                <code id="redirectUri"><?php echo htmlspecialchars($redirectUri); ?></code>
                <button class="btn btn-secondary" id="copyRedirectBtn"><?php echo htmlspecialchars(t('system.sso.copy')); ?></button>
            </div>

            <h4 class="signout-heading"><?php echo htmlspecialchars(t('system.sso.signout_heading')); ?></h4>
            <p class="card-desc"><?php echo htmlspecialchars(t('system.sso.signout_desc')); ?></p>
            <?php foreach ([['signout_analyst', $signoutAnalystUri], ['signout_portal', $signoutPortalUri]] as [$soKey, $soUri]): ?>
            <div class="redirect-uri-box">
                <span class="signout-label"><?php echo htmlspecialchars(t('system.sso.' . $soKey)); ?></span>
                <code><?php echo htmlspecialchars($soUri); ?></code>
                <button class="btn btn-secondary copy-signout-btn" type="button"><?php echo htmlspecialchars(t('system.sso.copy')); ?></button>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Providers -->
        <div class="settings-card">
            <?php /* Heading, description, then the button underneath and on the
                     LEFT — the same order as the Global settings card above,
                     whose Save sits under its own text. Previously this row was
                     `justify-content: space-between`, which threw the button to
                     the far right and left the three cards on this page with
                     their buttons in three different places. */ ?>
            <div class="providers-head">
                <h3 id="providers" style="margin:0;"><?php echo htmlspecialchars(t('system.sso.providers_heading')); ?></h3>
                <p class="card-desc" style="margin:var(--space-1, 4px) 0 0;"><?php echo htmlspecialchars(t('system.sso.providers_desc')); ?></p>
                <button class="add-btn" id="addProviderBtn"><?php echo htmlspecialchars(t('system.sso.add')); ?></button>
            </div>
            <table class="providers">
                <thead>
                    <tr><th><?php echo htmlspecialchars(t('system.sso.col_name')); ?></th><?php if ($ssoMultiTenant): ?><th><?php echo htmlspecialchars(t('system.sso.col_company')); ?></th><?php endif; ?><th><?php echo htmlspecialchars(t('system.sso.col_type')); ?></th><th><?php echo htmlspecialchars(t('system.sso.col_issuer')); ?></th><th><?php echo htmlspecialchars(t('system.sso.col_status')); ?></th><th><?php echo htmlspecialchars(t('system.sso.col_sync')); ?></th><th><?php echo htmlspecialchars(t('system.sso.col_auto_create')); ?></th><th style="text-align:right;"><?php echo htmlspecialchars(t('system.sso.col_actions')); ?></th></tr>
                </thead>
                <tbody id="providersBody">
                    <tr class="empty-row"><td colspan="<?php echo $ssoColspan; ?>"><?php echo htmlspecialchars(t('system.sso.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>

        <?php
        // People whose source is gone (#261): said here only when there are some,
        // with the way to Imported people (System -> Maintenance), where they are looked after.
        require_once __DIR__ . '/../../includes/services/directory_maintenance.php';
        $orphanCount = 0;
        try {
            $orphanConn = $ssoAdminConn ?? connectToDatabase();
            $orphanCount = DirectoryMaintenance::orphans($orphanConn, ActorContext::fromSession($orphanConn))['total'];
        }
        catch (Throwable $e) { error_log('[sso] orphan count: ' . $e->getMessage()); }
        if ($orphanCount > 0): ?>
        <div class="settings-card" id="orphans">
            <p class="card-desc" style="margin:0;"><?php echo htmlspecialchars(t('system.sso.maint_orphans_notice', ['n' => $orphanCount])); ?>
                <a href="../directory-maintenance/"><?php echo htmlspecialchars(t('system.sso.maint_orphans_review')); ?></a></p>
        </div>
        <?php endif; ?>
    </div>

    <!-- Add/Edit modal -->
    <div class="sso-modal-overlay" id="providerModal">
        <div class="sso-modal sys-modal sys-modal-xl" role="dialog" aria-modal="true">
            <div class="sso-modal-header sys-modal-head" id="modalTitle"><?php echo htmlspecialchars(t('system.sso.modal_add_title')); ?></div>
            <div class="sso-tabs" id="ssoTabs" role="tablist">
                <button type="button" data-tab="connection" class="active"><?php echo htmlspecialchars(t('system.sso.tab_connection')); ?></button>
                <button type="button" data-tab="signin"><?php echo htmlspecialchars(t('system.sso.tab_signin')); ?></button>
                <button type="button" data-tab="groups"><?php echo htmlspecialchars(t('system.sso.tab_groups')); ?></button>
                <button type="button" data-tab="portal"><?php echo htmlspecialchars(t('system.sso.tab_portal')); ?></button>
            </div>
            <div class="sso-modal-body sys-modal-body">
                <input type="hidden" id="providerId">
                <?php /* 3.5.0: four tab panels. An OIDC provider shows one at a time
                         (ssoApplyTabs()); LDAP and CardDAV, which use few of them,
                         show every panel as one page with no tab bar. */ ?>
                <div class="sso-tab-panel" data-tab="connection">
                <div class="form-field">
                    <label><?php echo htmlspecialchars(t('system.sso.field_protocol')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_protocol_hint')); ?></div>
                    <select id="fProtocol">
                        <option value="oidc"><?php echo htmlspecialchars(t('system.sso.protocol_oidc')); ?></option>
                        <option value="ldap"><?php echo htmlspecialchars(t('system.sso.protocol_ldap')); ?></option>
                        <?php /* 🔑 A CardDAV address book is a CONTACT SOURCE, not a
                                 sign-in method — an address book cannot authenticate
                                 anybody. So it lives on this screen because this is
                                 where "where do our people come from" is configured,
                                 and the option label says so plainly rather than
                                 letting somebody expect a login button from it. */ ?>
                        <option value="carddav"><?php echo htmlspecialchars(t('system.sso.protocol_carddav')); ?></option>
                    </select>
                    <?php if (!extension_loaded('ldap')): ?>
                        <div class="hint" style="color:var(--danger,#c0392b);margin-top:6px;"><?php echo htmlspecialchars(t('system.sso.ldap_ext_missing')); ?></div>
                    <?php endif; ?>
                </div>
                <div class="form-field">
                    <label><?php echo htmlspecialchars(t('system.sso.field_display_name')); ?></label>
                    <?php /* The hint is swapped per protocol by syncProtocolFields():
                             "shown on the login button" is a promise a CardDAV source
                             cannot keep, since it never appears on the login page. */ ?>
                    <div class="hint" id="displayNameHint"><?php echo htmlspecialchars(t('system.sso.field_display_name_hint')); ?></div>
                    <input type="text" id="fDisplayName" placeholder="<?php echo htmlspecialchars(t('system.sso.field_display_name_placeholder')); ?>">
                </div>

                <!-- ===== LDAP / Active Directory ===== -->
                <div id="ldapFields" style="display:none;">
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.ldap_preset')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.ldap_preset_hint')); ?></div>
                        <div class="issuer-row">
                            <button class="btn btn-secondary" id="presetAdBtn" type="button"><?php echo htmlspecialchars(t('system.sso.ldap_preset_ad')); ?></button>
                            <button class="btn btn-secondary" id="presetOpenldapBtn" type="button"><?php echo htmlspecialchars(t('system.sso.ldap_preset_openldap')); ?></button>
                        </div>
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_ldap_host')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_host_hint')); ?></div>
                        <input type="text" id="fLdapHost" placeholder="dc1.example.local">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_ldap_encryption')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.ldap_enc_hint')); ?></div>
                        <div class="enc-row">
                            <select id="fLdapEncryption">
                                <option value="none"><?php echo htmlspecialchars(t('system.sso.ldap_enc_none')); ?></option>
                                <option value="starttls"><?php echo htmlspecialchars(t('system.sso.ldap_enc_starttls')); ?></option>
                                <option value="ldaps"><?php echo htmlspecialchars(t('system.sso.ldap_enc_ldaps')); ?></option>
                            </select>
                            <input type="number" id="fLdapPort" placeholder="389" aria-label="<?php echo htmlspecialchars(t('system.sso.field_ldap_port')); ?>">
                        </div>
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_ldap_bind_dn')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_bind_dn_hint')); ?></div>
                        <input type="text" id="fLdapBindDn" placeholder="svc-freeitsm@example.local">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_ldap_bind_password')); ?></label>
                        <div class="hint" id="bindPasswordHint"><?php echo htmlspecialchars(t('system.sso.field_ldap_bind_password_hint')); ?></div>
                        <input type="password" id="fLdapBindPassword" autocomplete="new-password">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_ldap_base_dn')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_base_dn_hint')); ?></div>
                        <input type="text" id="fLdapBaseDn" placeholder="DC=example,DC=local">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_ldap_filter')); ?></label>
                        <div class="hint"><?php echo t('system.sso.field_ldap_filter_hint', ['token' => '<code>%s</code>']); ?></div>
                        <input type="text" id="fLdapFilter" placeholder="(&amp;(objectClass=user)(|(sAMAccountName=%s)(mail=%s)))">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.ldap_attrs_heading')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.ldap_attrs_desc')); ?></div>
                        <div class="ldap-attr-grid">
                            <div>
                                <span class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_attr_username')); ?></span>
                                <input type="text" id="fLdapAttrUsername" placeholder="sAMAccountName">
                            </div>
                            <div>
                                <span class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_attr_email')); ?></span>
                                <input type="text" id="fLdapAttrEmail" placeholder="mail">
                            </div>
                            <div>
                                <span class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_attr_name')); ?></span>
                                <input type="text" id="fLdapAttrName" placeholder="displayName">
                            </div>
                            <div>
                                <span class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_attr_guid')); ?></span>
                                <input type="text" id="fLdapAttrGuid" placeholder="objectGUID">
                            </div>
                        </div>
                        <div class="hint" style="margin-top:6px;"><?php echo t('system.sso.field_ldap_attr_guid_hint', ['ad' => '<code>objectGUID</code>', 'openldap' => '<code>entryUUID</code>']); ?></div>
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.ldap_groups_heading')); ?></label>
                        <div class="hint"><?php echo t('system.sso.ldap_groups_desc', ['strong' => '<strong>' . htmlspecialchars(t('system.sso.ldap_groups_desc_strong')) . '</strong>']); ?></div>
                        <div class="ldap-attr-grid">
                            <div>
                                <span class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_analyst_group')); ?></span>
                                <input type="text" id="fLdapAnalystGroup" placeholder="ITSM-Analysts">
                            </div>
                            <div>
                                <span class="hint"><?php echo htmlspecialchars(t('system.sso.field_ldap_user_group')); ?></span>
                                <input type="text" id="fLdapUserGroup" placeholder="ITSM-Users">
                            </div>
                        </div>
                        <div class="hint" style="margin-top:var(--space-2, 8px);"><?php echo htmlspecialchars(t('system.sso.field_ldap_group_filter')); ?></div>
                        <input type="text" id="fLdapGroupFilter" placeholder="(&amp;(objectClass=group)(member=%s))">
                        <div class="hint" style="margin-top:var(--space-2, 8px);"><?php echo htmlspecialchars(t('system.sso.field_ldap_group_base_dn')); ?></div>
                        <input type="text" id="fLdapGroupBaseDn" placeholder="<?php echo htmlspecialchars(t('system.sso.field_ldap_group_base_dn_placeholder')); ?>">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.ldap_test_heading')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.ldap_test_desc')); ?></div>
                        <div class="issuer-row">
                            <input type="text" id="fLdapTestUser" placeholder="<?php echo htmlspecialchars(t('system.sso.ldap_test_user')); ?>">
                            <input type="password" id="fLdapTestPass" placeholder="<?php echo htmlspecialchars(t('system.sso.ldap_test_pass')); ?>" autocomplete="new-password">
                            <button class="btn btn-test" id="testLdapBtn" type="button"><?php echo htmlspecialchars(t('system.sso.test')); ?></button>
                        </div>
                        <div class="test-result" id="ldapTestResult"></div>
                    </div>

                    <!-- Directory sync lives on provider.php now: it needs a page,
                         not the bottom of a scrolling dialog. This modal is reached
                         only for OIDC providers, which have none of it. -->
                </div>

                <!-- ===== CardDAV address book ===== -->
                <?php /* Four fields and a Test. Deliberately short: everything the
                         sync itself needs — what to do about an existing person, how
                         many missed runs before somebody counts as gone, the sanity
                         brake — is POLICY that already exists and is shared with
                         directory sync, so it does not get asked twice here. */ ?>
                <div id="carddavFields" style="display:none;">
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_carddav_url')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_carddav_url_hint')); ?></div>
                        <input type="text" id="fCardDavUrl" placeholder="https://dav.example.com/dav.php/addressbooks/jsmith/">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_carddav_username')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_carddav_username_hint')); ?></div>
                        <input type="text" id="fCardDavUsername" autocomplete="off">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_carddav_password')); ?></label>
                        <div class="hint" id="cardDavPasswordHint"><?php echo htmlspecialchars(t('system.sso.field_carddav_password_hint')); ?></div>
                        <input type="password" id="fCardDavPassword" autocomplete="new-password">
                    </div>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.field_carddav_auth')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_carddav_auth_hint')); ?></div>
                        <select id="fCardDavAuth">
                            <option value="auto"><?php echo htmlspecialchars(t('system.sso.carddav_auth_auto')); ?></option>
                            <option value="digest"><?php echo htmlspecialchars(t('system.sso.carddav_auth_digest')); ?></option>
                            <option value="basic"><?php echo htmlspecialchars(t('system.sso.carddav_auth_basic')); ?></option>
                        </select>
                    </div>
                    <?php /* The dialog CREATES the source; everything else is on
                             carddav.php. Which address book, and which groups or
                             tags inside it, need a list of tick boxes and a
                             multi-line test result — that is a page, and putting
                             it here is how provider.php's import settings ended
                             up below the fold and were presumed missing.

                             Test connection stays, because proving the
                             credentials work is worth doing before you commit to
                             creating anything. */ ?>
                    <div class="form-field">
                        <label><?php echo htmlspecialchars(t('system.sso.carddav_test')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.carddav_test_desc_create')); ?></div>
                        <div class="issuer-row">
                            <button class="btn btn-test" id="testCardDavBtn" type="button"><?php echo htmlspecialchars(t('system.sso.test')); ?></button>
                        </div>
                        <div class="test-result" id="cardDavTestResult"></div>
                    </div>
                </div><!-- /#carddavFields -->

                <!-- ===== OpenID Connect ===== -->
                <div id="oidcFields">
                <div class="form-field">
                    <label><?php echo htmlspecialchars(t('system.sso.field_issuer')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_issuer_hint')); ?></div>
                    <div class="issuer-row">
                        <input type="text" id="fIssuerUrl" placeholder="<?php echo htmlspecialchars(t('system.sso.field_issuer_placeholder')); ?>">
                        <button class="btn btn-test" id="testDiscoveryBtn" type="button"><?php echo htmlspecialchars(t('system.sso.test')); ?></button>
                    </div>
                    <div class="test-result" id="testResult"></div>
                </div>
                <div class="form-field">
                    <label><?php echo htmlspecialchars(t('system.sso.field_client_id')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_client_id_hint')); ?></div>
                    <input type="text" id="fClientId" placeholder="freeitsm-app">
                </div>
                <div class="form-field">
                    <label><?php echo htmlspecialchars(t('system.sso.field_client_secret')); ?></label>
                    <div class="hint" id="secretHint"><?php echo htmlspecialchars(t('system.sso.field_client_secret_hint')); ?></div>
                    <input type="password" id="fClientSecret" placeholder="" autocomplete="new-password">
                </div>
                <div class="form-field">
                    <label><?php echo htmlspecialchars(t('system.sso.field_scopes')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_scopes_hint')); ?></div>
                    <input type="text" id="fScopes" value="openid email profile">
                </div>
                </div><!-- /#oidcFields -->
                <div class="checkbox-field">
                    <input type="checkbox" id="fEnabled" checked>
                    <?php /* The description is swapped per protocol: "show this
                             provider's button on the login page" describes
                             nothing for an address book, which has no button —
                             but the checkbox itself still means something real
                             (whether the source is used at all), so it stays. */ ?>
                    <div class="cb-label"><strong><?php echo htmlspecialchars(t('system.sso.cb_enabled')); ?></strong><span id="enabledDesc"><?php echo htmlspecialchars(t('system.sso.cb_enabled_desc')); ?></span></div>
                </div>
                <?php /* Given an id so it can be hidden for CardDAV, where
                         "create the person the first time they sign in" describes
                         something that cannot happen — an address book signs
                         nobody in. */ ?>
                </div><!-- /connection -->
                <div class="sso-tab-panel" data-tab="signin">
                <?php /* 5.11.0. OIDC only, like the portal's own tick: a directory has no button. */ ?>
                <div class="checkbox-field" id="analystShowButtonField">
                    <input type="checkbox" id="fAnalystShowButton" checked>
                    <div class="cb-label"><strong><?php echo htmlspecialchars(t('system.sso.cb_analyst_show_button')); ?></strong><span><?php echo htmlspecialchars(t('system.sso.cb_analyst_show_button_desc')); ?></span></div>
                </div>
                <?php /* With the button hidden, pilot analysts need a way in that does not depend on
                         the email box (Global settings -> Route pilot analysts by their email). */ ?>
                <div class="form-field" id="pilotLinkNote" hidden>
                    <label><?php echo htmlspecialchars(t('system.sso.pilot_link')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.pilot_link_desc')); ?></div>
                    <div class="redirect-uri-box">
                        <code id="pilotLink"></code>
                        <button type="button" class="btn btn-secondary" id="copyPilotLinkBtn"><?php echo htmlspecialchars(t('system.sso.copy')); ?></button>
                    </div>
                </div>
                <!-- OIDC-only: LDAP has no email_verified claim to require. -->
                <div class="checkbox-field" id="requireVerifiedField">
                    <input type="checkbox" id="fRequireVerified">
                    <div class="cb-label"><strong><?php echo htmlspecialchars(t('system.sso.cb_verified')); ?></strong><span><?php echo t('system.sso.cb_verified_desc', ['claim' => '<code>email_verified: true</code>', 'claim_false' => '<code>email_verified: false</code>']); ?></span></div>
                </div>
                <div class="form-field" id="profileSyncModeField">
                    <label><?php echo htmlspecialchars(t('system.sso.field_profile_sync_mode')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_profile_sync_mode_hint')); ?></div>
                    <select id="fProfileSyncMode" style="width:100%;padding:var(--space-2, 8px);border:1px solid var(--border,#ccc);border-radius:var(--radius-sm, 4px);background:var(--surface,#fff);color:var(--text,#333);">
                        <option value="never"><?php echo htmlspecialchars(t('system.sso.profile_sync_never')); ?></option>
                        <option value="initial"><?php echo htmlspecialchars(t('system.sso.profile_sync_initial')); ?></option>
                        <option value="always"><?php echo htmlspecialchars(t('system.sso.profile_sync_always')); ?></option>
                    </select>
                </div>
                <div class="checkbox-field" id="autoCreateField">
                    <input type="checkbox" id="fAutoCreate">
                    <div class="cb-label"><strong><?php echo htmlspecialchars(t('system.sso.cb_autocreate_users')); ?></strong><span><?php echo htmlspecialchars(t('system.sso.cb_autocreate_users_desc')); ?></span></div>
                </div>
                <div class="checkbox-field" id="autoCreateAnalystsField">
                    <input type="checkbox" id="fAutoCreateAnalysts">
                    <div class="cb-label"><strong><?php echo htmlspecialchars(t('system.sso.cb_autocreate_analysts')); ?></strong><span><?php echo htmlspecialchars(t('system.sso.cb_autocreate_analysts_desc')); ?></span></div>
                </div>
                <div class="form-field" id="defaultModulesField">
                    <label><?php echo htmlspecialchars(t('system.sso.field_default_modules')); ?></label>
                    <div class="hint"><?php echo t('system.sso.field_default_modules_hint', ['example' => '<code>tickets, knowledge</code>', 'strong' => '<strong>' . htmlspecialchars(t('system.sso.field_default_modules_strong')) . '</strong>']); ?></div>
                    <input type="text" id="fDefaultModules" placeholder="<?php echo htmlspecialchars(t('system.sso.field_default_modules_placeholder')); ?>">
                </div>
                <?php /* 3.5.0: companies for auto-created analysts - multi-company only. */ ?>
                <?php if ($ssoMultiTenant): ?>
                <div class="form-field" id="jitCompanyField">
                    <label for="fJitCompany"><?php echo htmlspecialchars(t('system.sso.field_jit_company')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_jit_company_hint')); ?></div>
                    <select id="fJitCompany" style="width:100%;padding:var(--space-2, 8px);border:1px solid var(--border,#ccc);border-radius:var(--radius-sm, 4px);background:var(--surface,#fff);color:var(--text,#333);">
                        <option value="all"><?php echo htmlspecialchars(t('system.sso.jit_company_all')); ?></option>
                        <option value="provider"><?php echo htmlspecialchars(t('system.sso.jit_company_provider')); ?></option>
                        <option value="none"><?php echo htmlspecialchars(t('system.sso.jit_company_none')); ?></option>
                    </select>
                </div>
                <?php endif; ?>
                <div class="form-field" id="analystFallbackField">
                    <label><?php echo htmlspecialchars(t('system.sso.field_fallback_mode')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_fallback_mode_hint')); ?></div>
                    <select id="fAnalystFallbackMode" style="width:100%;padding:var(--space-2, 8px);border:1px solid var(--border,#ccc);border-radius:var(--radius-sm, 4px);background:var(--surface,#fff);color:var(--text,#333);">
                        <option value="confirm"><?php echo htmlspecialchars(t('system.sso.fallback_mode_confirm')); ?></option>
                        <option value="redirect"><?php echo htmlspecialchars(t('system.sso.fallback_mode_redirect')); ?></option>
                        <option value="block"><?php echo htmlspecialchars(t('system.sso.fallback_mode_block')); ?></option>
                    </select>
                </div>
                </div><!-- /signin -->
                <div class="sso-tab-panel" data-tab="groups">
                <?php /* SSO groups (3.5.0) - includes/sso_claims.php. Everything here is
                         chosen, not typed: groups come from what the provider has sent at
                         sign-in (sso_groups_seen) and what a group gives comes from a team. */ ?>
                <div id="claimMappingFields">
                    <p class="sso-tab-intro"><?php echo htmlspecialchars(t('system.sso.claims_intro')); ?></p>
                    <?php /* Ed: someone new to this gets lost - point them at the guide. */ ?>
                    <div class="sso-guide-link">
                        <a href="../help/sso-groups.php" target="_blank" rel="noopener"><?php echo htmlspecialchars(t('system.sso.claims_guide')); ?> &#8599;</a>
                        <span><?php echo htmlspecialchars(t('system.sso.claims_guide_hint')); ?></span>
                    </div>
                    <div class="form-field">
                        <label for="fOidcGroupClaimSel"><?php echo htmlspecialchars(t('system.sso.field_group_claim')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_group_claim_hint')); ?></div>
                        <select id="fOidcGroupClaimSel">
                            <option value=""><?php echo htmlspecialchars(t('system.sso.claims_off')); ?></option>
                            <option value="groups">groups</option>
                            <option value="roles">roles</option>
                            <option value="realm_access.roles">realm_access.roles (Keycloak)</option>
                            <option value="__other"><?php echo htmlspecialchars(t('system.sso.claims_other')); ?></option>
                        </select>
                        <input type="text" id="fOidcGroupClaimOther" maxlength="100" style="display:none;margin-top:6px;"
                               placeholder="<?php echo htmlspecialchars(t('system.sso.claims_other_ph')); ?>">
                    </div>
                    <div id="claimGroupBits">
                    <?php /* Some providers (Microsoft Entra) send codes, not names: name
                             each group here once and every dropdown shows the name. */ ?>
                    <div class="form-field" id="ssoSeenField" style="margin-bottom:18px;">
                        <label><?php echo htmlspecialchars(t('system.sso.field_groups_seen')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_groups_seen_hint')); ?></div>
                        <table class="sso-map">
                            <thead><tr><th><?php echo htmlspecialchars(t('system.sso.col_code')); ?></th><th><?php echo htmlspecialchars(t('system.sso.col_group_name')); ?></th><th><?php echo htmlspecialchars(t('system.sso.col_last_seen')); ?></th></tr></thead>
                            <tbody id="ssoSeenRows"></tbody>
                        </table>
                    </div>
                        <div class="form-field">
                            <label><?php echo htmlspecialchars(t('system.sso.field_claim_analyst_group')); ?></label>
                            <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_claim_analyst_group_hint')); ?></div>
                            <div class="sso-group-picker" id="pickAnalystGroup"></div>
                        </div>
                        <div class="form-field">
                            <label><?php echo htmlspecialchars(t('system.sso.field_claim_admin_group')); ?></label>
                            <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_claim_admin_group_hint')); ?></div>
                            <div class="sso-group-picker" id="pickAdminGroup"></div>
                        </div>
                        <div class="form-field">
                            <label><?php echo htmlspecialchars(t('system.sso.field_group_teams')); ?></label>
                            <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_group_teams_hint')); ?></div>
                            <?php if ($ssoTeams): ?>
                            <table class="sso-map">
                                <thead><tr><th><?php echo htmlspecialchars(t('system.sso.col_group')); ?></th><th><?php echo htmlspecialchars(t('system.sso.col_team')); ?></th><th></th></tr></thead>
                                <tbody id="ssoMapRows"></tbody>
                            </table>
                            <button type="button" class="btn btn-secondary" id="ssoMapAdd" style="margin-top:var(--space-2, 8px);"><?php echo htmlspecialchars(t('system.sso.map_add')); ?></button>
                            <?php else: ?>
                            <div class="hint" style="padding:10px;border:1px dashed var(--border,#ccc);border-radius:var(--radius-md, 6px);"><?php echo htmlspecialchars(t('system.sso.no_teams')); ?>
                                <a href="../teams/"><?php echo htmlspecialchars(t('system.sso.go_teams')); ?></a></div>
                            <?php endif; ?>
                        </div>
                        <div id="oidcLastSeen" style="font-size:var(--font-size-sm, 12px);color:var(--text-muted,#666);margin-top:6px;"></div>
                    </div>
                </div>
                </div><!-- /groups -->
                <div class="sso-tab-panel" data-tab="portal">
                <?php /* GH #147. OIDC only: a directory has nothing to redirect to
                         and no button. */ ?>
                <div id="portalRoutingFields">
                    <div class="form-field">
                        <label for="fPortalDomains"><?php echo htmlspecialchars(t('system.sso.field_portal_domains')); ?></label>
                        <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_portal_domains_hint')); ?></div>
                        <textarea id="fPortalDomains" rows="3" placeholder="company.com" style="width:100%;padding:var(--space-2, 8px);border:1px solid var(--border,#ccc);border-radius:var(--radius-sm, 4px);background:var(--surface,#fff);color:var(--text,#333);font-family:inherit;box-sizing:border-box;"></textarea>
                    </div>
                    <div class="checkbox-field">
                        <input type="checkbox" id="fPortalShowButton" checked>
                        <div class="cb-label"><strong><?php echo htmlspecialchars(t('system.sso.cb_portal_show_button')); ?></strong><span><?php echo htmlspecialchars(t('system.sso.cb_portal_show_button_desc')); ?></span></div>
                    </div>
                </div>
                <?php if ($ssoMultiTenant): ?>
                <div class="form-field" id="tenantField">
                    <label><?php echo htmlspecialchars(t('system.sso.field_company')); ?></label>
                    <div class="hint"><?php echo htmlspecialchars(t('system.sso.field_company_hint')); ?></div>
                    <select id="fTenant">
                        <option value=""><?php echo htmlspecialchars(t('system.sso.field_company_global')); ?></option>
                        <?php foreach ($ssoTenants as $tn): ?>
                            <option value="<?php echo (int)$tn['id']; ?>"><?php echo htmlspecialchars($tn['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                </div><!-- /portal -->
            </div>
            <div class="sso-modal-footer sys-modal-foot">
                <button class="btn btn-secondary" id="cancelModalBtn" type="button"><?php echo htmlspecialchars(t('system.sso.cancel')); ?></button>
                <button class="btn btn-primary" id="saveProviderBtn" type="button"><?php echo htmlspecialchars(t('system.sso.save')); ?></button>
            </div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <?php /* The "what if" before a source is deleted (#261): DirectoryMaintenance.previewDelete(). */ ?>
    <script src="../../assets/js/directory-maintenance.js?v=7"></script>
    <script>
    const API = '<?php echo $path_prefix; ?>api/';
    const MULTI_TENANT = <?php echo $ssoMultiTenant ? 'true' : 'false'; ?>;
    const SSO_COLSPAN = <?php echo $ssoColspan; ?>;
    const SSO_TEAMS = <?php echo json_encode(array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name'], 'active' => (int)$t['is_active'] === 1], $ssoTeams), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    let providers = [];

    // ---------- Global switches ----------
    /* Both switches are plain unchecked in the markup, so a failed load looked
       EXACTLY like "single sign-on off, local login off" — and one of those is a
       lock-out. Worse, Save would then have written that guess back as fact.
       So: a failure says so, and Save refuses until the real values have arrived. */
    let globalLoaded = false;

    function setGlobalLoadFailed(failed) {
        globalLoaded = !failed;
        document.getElementById('globalLoadError').hidden = !failed;
        document.getElementById('ssoEnabled').disabled = failed;
        document.getElementById('localLoginEnabled').disabled = failed;
        document.getElementById('routePilotByEmail').disabled = failed;
        document.getElementById('saveGlobalBtn').disabled = failed;
    }

    async function loadGlobal() {
        try {
            const r = await fetch(API + 'settings/get_system_settings.php');
            const d = await r.json();
            if (!d.success) throw new Error(d.error || 'unsuccessful response');
            document.getElementById('ssoEnabled').checked = d.settings.sso_enabled === '1';
            // Absent means ON — never leave the fallback login looking switched off.
            document.getElementById('localLoginEnabled').checked = d.settings.local_login_enabled !== '0';
            localWasOn = document.getElementById('localLoginEnabled').checked;
            // Absent means ON too - installs from before the setting keep routing pilots.
            document.getElementById('routePilotByEmail').checked = d.settings.sso_route_pilot_by_email !== '0';
            syncLocalOffNote();
            setGlobalLoadFailed(false);
        } catch (e) {
            console.error(e);
            setGlobalLoadFailed(true);
        }
    }
    document.getElementById('retryGlobalBtn').addEventListener('click', loadGlobal);

    // GH #561: while local login is off, say how to get back in (?local=1) and
    // how many administrators that still lets in. Switching it off asks first.
    let localWasOn = true;
    const LOCAL_ADMIN_COUNT = <?php echo json_encode($localAdminCount); ?>;
    function syncLocalOffNote() {
        document.getElementById('localOffNote').hidden = document.getElementById('localLoginEnabled').checked;
    }
    document.getElementById('localLoginEnabled').addEventListener('change', syncLocalOffNote);

    document.getElementById('saveGlobalBtn').addEventListener('click', async function () {
        if (!globalLoaded) return;              // never save a state we never read
        const turningOff = localWasOn && !document.getElementById('localLoginEnabled').checked;
        if (turningOff && window.showConfirm) {
            const ok = await showConfirm({
                title:   window.t('system.sso.local_off_confirm_title'),
                message: window.t('system.sso.local_off_confirm', { url: <?php echo json_encode($breakGlassUrl); ?> })
                         + (LOCAL_ADMIN_COUNT === 0 ? '\n\n' + window.t('system.sso.local_off_none') : ''),
                okLabel: window.t('system.sso.save'),
                okClass: LOCAL_ADMIN_COUNT === 0 ? 'danger' : undefined
            });
            if (!ok) return;
        }
        this.disabled = true;
        const settings = {
            sso_enabled: document.getElementById('ssoEnabled').checked ? '1' : '0',
            local_login_enabled: document.getElementById('localLoginEnabled').checked ? '1' : '0',
            sso_route_pilot_by_email: document.getElementById('routePilotByEmail').checked ? '1' : '0'
        };
        try {
            const r = await fetch(API + 'settings/save_system_settings.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ settings })
            });
            const d = await r.json();
            if (d.success) localWasOn = settings.local_login_enabled === '1';
            showToast(d.success ? window.t('system.sso.global_saved') : window.t('system.sso.error', { error: d.error }), d.success ? 'success' : 'error');
        } catch (e) { showToast(window.t('system.sso.save_failed'), 'error'); }
        this.disabled = !globalLoaded;
    });

    // ---------- A hidden provider's own sign-in address ----------
    // Shown for a SAVED OIDC provider with "Show the button on the analyst login" unticked: the
    // way in for its pilot analysts that does not depend on the email box (which Global
    // settings -> Route pilot analysts by their email can switch off). An unsaved one has no id yet.
    const PILOT_LINK_BASE = <?php echo json_encode($signoutAnalystUri . 'api/auth/oidc_login.php?provider='); ?>;
    function syncPilotLink() {
        const id = document.getElementById('providerId').value;
        const show = !!id && document.getElementById('fProtocol').value === 'oidc'
                  && !document.getElementById('fAnalystShowButton').checked;
        document.getElementById('pilotLinkNote').hidden = !show;
        document.getElementById('pilotLink').textContent = show ? PILOT_LINK_BASE + encodeURIComponent(id) : '';
    }
    document.getElementById('fAnalystShowButton').addEventListener('change', syncPilotLink);
    document.getElementById('copyPilotLinkBtn').addEventListener('click', function () {
        copyToClipboard(document.getElementById('pilotLink').textContent).then(ok => showToast(
            ok ? window.t('system.sso.pilot_link_copied') : 'Could not copy - your browser blocked it.',
            ok ? 'success' : 'error'));
    });

    // ---------- Redirect URI copy ----------
    document.getElementById('copyRedirectBtn').addEventListener('click', function () {
        const txt = document.getElementById('redirectUri').textContent;
        // copyToClipboard(), not navigator.clipboard directly - see clipboard.js.
        copyToClipboard(txt).then(ok => showToast(
            ok ? window.t('system.sso.redirect_copied') : 'Could not copy - your browser blocked it.',
            ok ? 'success' : 'error'));
    });
    document.querySelectorAll('.copy-signout-btn').forEach(btn => btn.addEventListener('click', function () {
        const txt = this.parentElement.querySelector('code').textContent;
        copyToClipboard(txt).then(ok => showToast(
            ok ? window.t('system.sso.signout_copied') : 'Could not copy - your browser blocked it.',
            ok ? 'success' : 'error'));
    }));

    // ---------- Providers list ----------
    function esc(s) { return (s ?? '').toString().replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])); }

    async function loadProviders() {
        try {
            const r = await fetch(API + 'system/get_sso_providers.php');
            const d = await r.json();
            providers = d.success ? d.providers : [];
        } catch (e) { providers = []; }
        renderProviders();
    }

    /* Feather-style outline icons at 24px, sized down by CSS — the same set and
       the same stroke weight as System → Integrations, so the two screens do
       not look like they were built by different people. `currentColor` so the
       hover and danger states tint the glyph without a second rule. */
    const ICON_CONFIGURE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="21" x2="4" y2="14"></line><line x1="4" y1="10" x2="4" y2="3"></line><line x1="12" y1="21" x2="12" y2="12"></line><line x1="12" y1="8" x2="12" y2="3"></line><line x1="20" y1="21" x2="20" y2="16"></line><line x1="20" y1="12" x2="20" y2="3"></line><line x1="1" y1="14" x2="7" y2="14"></line><line x1="9" y1="8" x2="15" y2="8"></line><line x1="17" y1="16" x2="23" y2="16"></line></svg>';
    const ICON_EDIT      = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>';
    const ICON_DELETE    = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>';

    function renderProviders() {
        const body = document.getElementById('providersBody');
        if (!providers.length) {
            body.innerHTML = '<tr class="empty-row"><td colspan="' + SSO_COLSPAN + '">' + window.t('system.sso.no_providers', { add: '<strong>' + window.t('system.sso.add_strong') + '</strong>' }) + '</td></tr>';
            return;
        }
        body.innerHTML = providers.map(p => {
            const isLdap    = p.protocol === 'ldap';
            const isCardDav = p.protocol === 'carddav';
            // "Issuer" is an OIDC idea; for a directory show where we connect
            // to, and for an address book show its URL.
            // ⚠️ `isLdap ? … : issuer_url` gave a CardDAV row a BLANK target and
            // an OIDC badge, because "not LDAP" quietly stopped meaning OIDC.
            const target = isLdap    ? ((p.ldap_host || '') + (p.ldap_port ? ':' + p.ldap_port : ''))
                         : isCardDav ? (p.carddav_url || '')
                         : (p.issuer_url || '');
            const badge  = isLdap    ? window.t('system.sso.ldap_badge')
                         : isCardDav ? window.t('system.sso.carddav_badge')
                         : window.t('system.sso.oidc_badge');
            return `
            <tr>
                <td><strong>${esc(p.display_name)}</strong></td>
                ${MULTI_TENANT ? `<td>${p.tenant_name ? esc(p.tenant_name) : '<span class="tenant-global">' + window.t('system.sso.global_badge') + '</span>'}</td>` : ''}
                <td><span class="proto-badge">${badge}</span></td>
                <td class="issuer-cell" title="${esc(target)}">${esc(target)}</td>
                <td><span class="status-badge ${p.enabled ? 'on' : 'off'}">${p.enabled ? window.t('system.sso.enabled') : window.t('system.sso.disabled')}</span></td>
                <?php /* Profile sync is an OIDC feature (#155): LDAP keeps details
                         up to date through its own directory sync, so its row says
                         "not applicable" rather than showing a setting it ignores. */ ?>
                <td>${p.protocol !== 'oidc' ? '<span class="jit-off">' + window.t('system.sso.jit_na') + '</span>' : (() => {
                    const mode = p.profile_sync_mode || 'never';
                    const label = mode === 'never' ? window.t('system.sso.sync_pill_never')
                                : mode === 'initial' ? window.t('system.sso.sync_pill_initial')
                                : window.t('system.sso.sync_pill_always');
                    return '<span class="badge-sync ' + esc(mode) + '">' + esc(label) + '</span>';
                })()}</td>
                <?php /* "Auto-create on first sign-in" cannot apply to something
                         nobody signs in through, so a CardDAV row says "not
                         applicable" rather than "Off" — Off implies a setting
                         somebody could turn on. */ ?>
                <td>${isCardDav
                        ? '<span class="jit-off">' + window.t('system.sso.jit_na') + '</span>'
                        : (() => {
                            const u = !!p.auto_create_users;
                            const a = !!p.auto_create_analysts;
                            if (u && a) return '<span class="badge-jit">' + window.t('system.sso.jit_both') + '</span>';
                            if (a)      return '<span class="badge-jit">' + window.t('system.sso.jit_analyst') + '</span>';
                            if (u)      return '<span class="badge-jit">' + window.t('system.sso.jit_user') + '</span>';
                            return '<span class="jit-off">' + window.t('system.sso.jit_off') + '</span>';
                        })()}</td>
                <td style="text-align:right;">
                    ${(isLdap || isCardDav)
                        /* A directory has a connection, a sign-in scope, group gating, an
                           import scope, attribute mapping, safety settings and a run
                           history. That is a page, not a dialog — the import section
                           ended up below the fold in the modal and people reasonably
                           concluded it was not there. OIDC keeps the dialog: an issuer,
                           a client id and a secret genuinely is a dialog's worth.

                           A CardDAV source went the same way within a day of existing:
                           a connection, a book to choose, a multi-line test result and a
                           list of groups to tick. The dialog had already needed sticky
                           chrome to stay usable, which was the same warning sign. */
                        ? `<a class="table-action-btn" href="${isCardDav ? 'carddav' : 'provider'}.php?id=${p.id}" title="${esc(window.t('system.sso.configure'))}" aria-label="${esc(window.t('system.sso.configure'))}">${ICON_CONFIGURE}</a>`
                        : `<button class="table-action-btn" data-edit="${p.id}" title="${esc(window.t('system.sso.edit'))}" aria-label="${esc(window.t('system.sso.edit'))}">${ICON_EDIT}</button>`
                          /* Microsoft Entra ID can also be a people source, read through
                             Graph with the same app registration: entra.php. Mirrors
                             entraIsEntraIssuer() in includes/entra_sync.php. */
                          + (/^https:\/\/(login\.microsoftonline\.(com|us)|login\.chinacloudapi\.cn|sts\.windows\.net)\//i.test(p.issuer_url || '')
                              ? `<a class="table-action-btn" href="entra.php?id=${p.id}" title="${esc(window.t('system.sso.entra_configure_sync'))}" aria-label="${esc(window.t('system.sso.entra_configure_sync'))}">${ICON_CONFIGURE}</a>`
                              : '')}
                    <button class="table-action-btn danger" data-del="${p.id}" title="${esc(window.t('system.sso.delete'))}" aria-label="${esc(window.t('system.sso.delete'))}">${ICON_DELETE}</button>
                </td>
            </tr>`;
        }).join('');
    }

    // ---------- Modal ----------
    const modal = document.getElementById('providerModal');
    const $ = id => document.getElementById(id);

    // Defaults per directory flavour. These mirror ldapFlavourDefaults() in
    // includes/ldap.php — if you change one, change the other.
    const LDAP_PRESETS = {
        ad: {
            port: 389, encryption: 'none',
            filter: '(&(objectClass=user)(|(sAMAccountName=%s)(userPrincipalName=%s)(mail=%s)))',
            username: 'sAMAccountName', email: 'mail', name: 'displayName', guid: 'objectGUID',
            // LDAP_MATCHING_RULE_IN_CHAIN: walks NESTED groups, which memberOf cannot.
            groupFilter: '(&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%s))'
        },
        openldap: {
            port: 389, encryption: 'none',
            filter: '(&(objectClass=inetOrgPerson)(|(uid=%s)(mail=%s)))',
            username: 'uid', email: 'mail', name: 'cn', guid: 'entryUUID',
            groupFilter: '(&(objectClass=groupOfNames)(member=%s))'
        }
    };
    function applyPreset(which) {
        const d = LDAP_PRESETS[which];
        $('fLdapPort').value = d.port;
        $('fLdapEncryption').value = d.encryption;
        $('fLdapFilter').value = d.filter;
        $('fLdapAttrUsername').value = d.username;
        $('fLdapAttrEmail').value = d.email;
        $('fLdapAttrName').value = d.name;
        $('fLdapAttrGuid').value = d.guid;
        $('fLdapGroupFilter').value = d.groupFilter;
        showToast(window.t('system.sso.ldap_preset_applied'), 'success');
    }
    $('presetAdBtn').addEventListener('click', () => applyPreset('ad'));
    $('presetOpenldapBtn').addEventListener('click', () => applyPreset('openldap'));

    /** Show only the fields that belong to the selected protocol. */
    function syncProtocolFields() {
        // ⚠️ Three protocols now, so `isLdap ? a : b` is no longer a complete
        // question — written that way, choosing CardDAV showed the OIDC fields,
        // because "not LDAP" used to mean OIDC and silently stopped meaning it.
        const proto      = $('fProtocol').value;
        const isLdap     = proto === 'ldap';
        const isCardDav  = proto === 'carddav';
        const isOidc     = proto === 'oidc';
        $('ldapFields').style.display    = isLdap    ? '' : 'none';
        $('carddavFields').style.display = isCardDav ? '' : 'none';
        $('oidcFields').style.display    = isOidc    ? '' : 'none';
        // email_verified is an OIDC claim; it means nothing for a directory bind
        // and nothing at all for an address book.
        $('requireVerifiedField').style.display = isOidc ? '' : 'none';
        // 🔑 Nor does "create them on first sign-in": an address book cannot
        // sign anybody in, so offering the toggle would promise something that
        // can never happen.
        $('autoCreateField').style.display = isCardDav ? 'none' : '';
        $('autoCreateAnalystsField').style.display = isCardDav ? 'none' : '';   // LDAP uses this one too
        // Discussion #155. Only the OIDC callback reads these two: LDAP signs in
        // through a password form, so there is no redirect to fall back from,
        // and it keeps details up to date through its own directory sync.
        // The fallback only applies when analysts are NOT auto-created.
        const autoAnalysts = $('fAutoCreateAnalysts').checked;
        $('analystFallbackField').style.display = (isOidc && !autoAnalysts) ? '' : 'none';
        $('profileSyncModeField').style.display = isOidc ? '' : 'none';
        $('portalRoutingFields').style.display = isOidc ? '' : 'none';   // GH #147
        $('analystShowButtonField').style.display = isOidc ? '' : 'none';   // 5.11.0
        syncPilotLink();
        $('claimMappingFields').style.display = isOidc ? '' : 'none';   // SSO groups (3.5.0)
        ssoApplyTabs();
        // "Default module access for auto-created analysts" describes the
        // accounts JIT sign-in creates, so it only shows while that is on.
        // Nothing signs in through an address book, so there are none.
        $('defaultModulesField').style.display = (!isCardDav && autoAnalysts) ? '' : 'none';
        if ($('jitCompanyField')) $('jitCompanyField').style.display = (!isCardDav && autoAnalysts) ? '' : 'none';   // 3.5.0
        // "Shown on the login button" is false for an address book.
        $('displayNameHint').textContent = isCardDav
            ? window.t('system.sso.field_display_name_hint_carddav')
            : window.t('system.sso.field_display_name_hint');
        // Nor is "show this provider's button on the login page" — but the
        // checkbox still means "use this source at all", so it stays and only
        // its description changes.
        $('enabledDesc').textContent = isCardDav
            ? window.t('system.sso.cb_enabled_desc_carddav')
            : window.t('system.sso.cb_enabled_desc');
    }
    $('fProtocol').addEventListener('change', syncProtocolFields);
    $('fAutoCreateAnalysts').addEventListener('change', syncProtocolFields);

    // ===== 3.5.0: tabs, and the SSO groups panel =====
    let ssoTab = 'connection';
    function ssoShowTab(name) {
        ssoTab = name;
        document.querySelectorAll('#ssoTabs button').forEach(b => b.classList.toggle('active', b.getAttribute('data-tab') === name));
        ssoApplyTabs();
    }
    // OIDC: one panel at a time. LDAP / CardDAV: every panel, no tab bar.
    function ssoApplyTabs() {
        const isOidc = $('fProtocol').value === 'oidc';
        $('ssoTabs').style.display = isOidc ? '' : 'none';
        document.querySelectorAll('.sso-tab-panel').forEach(p => {
            p.style.display = (!isOidc || p.getAttribute('data-tab') === ssoTab) ? '' : 'none';
        });
    }
    document.querySelectorAll('#ssoTabs button').forEach(b => b.addEventListener('click', () => ssoShowTab(b.getAttribute('data-tab'))));

    const SSO_COMMON_CLAIMS = ['groups', 'roles', 'realm_access.roles'];
    function ssoGroupClaimSet(v) {
        const known = v === '' || SSO_COMMON_CLAIMS.includes(v);
        $('fOidcGroupClaimSel').value = known ? v : '__other';
        $('fOidcGroupClaimOther').value = known ? '' : v;
        ssoSyncClaimUi();
    }
    function ssoGroupClaimGet() {
        return $('fOidcGroupClaimSel').value === '__other' ? $('fOidcGroupClaimOther').value.trim() : $('fOidcGroupClaimSel').value;
    }
    function ssoSyncClaimUi() {
        $('fOidcGroupClaimOther').style.display = $('fOidcGroupClaimSel').value === '__other' ? '' : 'none';
        $('claimGroupBits').style.display = ssoGroupClaimGet() !== '' || $('fOidcGroupClaimSel').value === '__other' ? '' : 'none';
    }
    $('fOidcGroupClaimSel').addEventListener('change', ssoSyncClaimUi);
    $('fOidcGroupClaimOther').addEventListener('input', ssoSyncClaimUi);

    // ===== Group pickers (3.5.0) =====
    // A group is CHOSEN from the ones the provider has sent, shown by the name the
    // admin gave it (System -> SSO -> Groups seen) - Microsoft Entra sends codes.
    // "Type a group..." remains for a group nobody has signed in with yet.
    let ssoSeenList = [];   // [{group, label, last_seen}]
    function ssoSeenKnown(v) { v = String(v || '').toLocaleLowerCase(); return ssoSeenList.some(g => g.group.toLocaleLowerCase() === v); }
    function ssoGroupText(g) {
        const code = g.group.length > 24 ? g.group.slice(0, 8) + '…' : g.group;
        return g.label ? g.label + (g.label === g.group ? '' : '  (' + code + ')') : g.group;
    }
    function ssoPickerOptions(value) {
        let html = '<option value="">' + esc(window.t('system.sso.group_none')) + '</option>';
        let found = false;
        ssoSeenList.forEach(g => {
            const sel = value && g.group.toLocaleLowerCase() === String(value).toLocaleLowerCase();
            if (sel) found = true;
            html += '<option value="' + esc(g.group) + '"' + (sel ? ' selected' : '') + '>' + esc(ssoGroupText(g)) + '</option>';
        });
        if (value && !found) html += '<option value="' + esc(value) + '" selected>' + esc(value + ' - ' + window.t('system.sso.group_unseen_tag')) + '</option>';
        html += '<option value="__type">' + esc(window.t('system.sso.group_type')) + '</option>';
        return html;
    }
    function ssoPickerHtml(value) {
        return '<select class="sso-pick-sel">' + ssoPickerOptions(value) + '</select>'
             + '<input type="text" class="sso-pick-text" maxlength="255" autocomplete="off" style="display:none;margin-top:6px;" placeholder="' + esc(window.t('system.sso.group_type_ph')) + '">'
             + '<div class="sso-group-warn"></div>';
    }
    function ssoPickerMount(el, value) { if (el) { el.innerHTML = ssoPickerHtml(value || ''); ssoPickerWarn(el); } }
    function ssoPickerValue(el) {
        if (!el) return '';
        const sel = el.querySelector('.sso-pick-sel');
        return sel.value === '__type' ? el.querySelector('.sso-pick-text').value.trim() : sel.value;
    }
    // A group nobody has signed in with yet is allowed, but said out loud - a
    // misspelt one would quietly match nobody.
    function ssoPickerWarn(el) {
        const w = el.querySelector('.sso-group-warn');
        const v = ssoPickerValue(el);
        w.textContent = (v && !ssoSeenKnown(v)) ? window.t('system.sso.group_not_seen') : '';
    }
    document.addEventListener('change', e => {
        if (!e.target.classList || !e.target.classList.contains('sso-pick-sel')) return;
        const el = e.target.closest('.sso-group-picker');
        el.querySelector('.sso-pick-text').style.display = e.target.value === '__type' ? '' : 'none';
        if (e.target.value === '__type') el.querySelector('.sso-pick-text').focus();
        ssoPickerWarn(el);
    });
    document.addEventListener('input', e => {
        if (e.target.classList && e.target.classList.contains('sso-pick-text')) ssoPickerWarn(e.target.closest('.sso-group-picker'));
    });
    // A name typed in "Groups seen" shows in every dropdown straight away.
    function ssoPickersRefresh() {
        document.querySelectorAll('.sso-group-picker').forEach(el => {
            const sel = el.querySelector('.sso-pick-sel');
            if (sel.value === '__type') return;
            const v = sel.value;
            sel.innerHTML = ssoPickerOptions(v);
        });
    }
    function ssoSeenLoad(list) {
        ssoSeenList = (list || []).map(g => ({ group: g.group, label: g.label || null, last_seen: g.last_seen || null }));
        const body = $('ssoSeenRows');
        $('ssoSeenField').style.display = ssoSeenList.length ? '' : 'none';
        body.innerHTML = ssoSeenList.map((g, i) =>
            '<tr><td><code style="font-size:var(--font-size-sm, 12px);word-break:break-all;">' + esc(g.group) + '</code></td>'
          + '<td><input type="text" class="sso-label" data-i="' + i + '" maxlength="100" value="' + esc(g.label || '') + '" placeholder="' + esc(window.t('system.sso.group_name_ph')) + '"></td>'
          + '<td style="white-space:nowrap;font-size:var(--font-size-sm, 12px);color:var(--text-muted,#666);">' + esc(g.last_seen && window.fmtDateTime ? window.fmtDateTime(g.last_seen) : (g.last_seen || '')) + '</td></tr>').join('');
        body.querySelectorAll('.sso-label').forEach(inp => inp.addEventListener('input', () => {
            ssoSeenList[+inp.dataset.i].label = inp.value.trim() || null;
            ssoPickersRefresh();
        }));
    }
    function ssoSeenCollect() {
        return ssoSeenList.map(g => ({ group: g.group, label: g.label || '' }));
    }
    function ssoNameOf(code) {
        const g = ssoSeenList.find(x => x.group.toLocaleLowerCase() === String(code).toLocaleLowerCase());
        return g && g.label ? g.label : code;
    }

    // Group -> team rows.
    function ssoTeamOptions(selected, fallbackName) {
        let html = '<option value="">' + esc(window.t('system.sso.choose_team')) + '</option>';
        let found = false;
        SSO_TEAMS.forEach(t => {
            if (t.id === selected) found = true;
            html += '<option value="' + t.id + '"' + (t.id === selected ? ' selected' : '') + '>' + esc(t.name + (t.active ? '' : ' (' + window.t('system.sso.inactive') + ')')) + '</option>';
        });
        if (selected && !found) html += '<option value="' + selected + '" selected>' + esc(fallbackName || ('#' + selected)) + '</option>';
        return html;
    }
    function ssoMapAddRow(group, teamId, teamName) {
        const body = $('ssoMapRows');
        if (!body) return;
        const tr = document.createElement('tr');
        tr.innerHTML = '<td><div class="sso-group-picker"></div></td>'
            + '<td><select>' + ssoTeamOptions(teamId || 0, teamName) + '</select></td>'
            + '<td><button type="button" class="btn btn-secondary" title="' + esc(window.t('system.sso.map_remove')) + '">&times;</button></td>';
        ssoPickerMount(tr.querySelector('.sso-group-picker'), group || '');
        tr.querySelector('button').addEventListener('click', () => tr.remove());
        body.appendChild(tr);
    }
    function ssoMapLoad(rows) {
        const body = $('ssoMapRows');
        if (!body) return;
        body.innerHTML = '';
        rows.forEach(r => ssoMapAddRow(r.group, r.team_id, r.team_name));
        if (!rows.length) ssoMapAddRow('', 0);
    }
    function ssoMapCollect() {
        const body = $('ssoMapRows');
        if (!body) return undefined;   // no teams yet: leave any stored rows alone
        return Array.from(body.querySelectorAll('tr')).map(tr => ({
            group: ssoPickerValue(tr.querySelector('.sso-group-picker')),
            team_id: parseInt(tr.querySelector('td:nth-child(2) select').value, 10) || 0
        })).filter(r => r.group !== '' || r.team_id);
    }
    if ($('ssoMapAdd')) $('ssoMapAdd').addEventListener('click', () => ssoMapAddRow('', 0));

    function openModal(p) {
        document.getElementById('testResult').className = 'test-result';
        $('ldapTestResult').className = 'test-result';
        $('ldapTestResult').textContent = '';
        document.getElementById('modalTitle').textContent = p ? window.t('system.sso.modal_edit_title') : window.t('system.sso.modal_add_title');
        document.getElementById('providerId').value = p ? p.id : '';
        document.getElementById('fDisplayName').value = p ? p.display_name : '';
        document.getElementById('fIssuerUrl').value = p ? p.issuer_url : '';

        // --- LDAP ---
        $('fProtocol').value = p ? (p.protocol || 'oidc') : 'oidc';
        $('fLdapHost').value = p ? (p.ldap_host || '') : '';
        $('fLdapPort').value = p ? (p.ldap_port || '') : '';
        $('fLdapEncryption').value = p ? (p.ldap_encryption || 'none') : 'none';
        $('fLdapBindDn').value = p ? (p.ldap_bind_dn || '') : '';
        $('fLdapBaseDn').value = p ? (p.ldap_base_dn || '') : '';
        $('fLdapFilter').value = p ? (p.ldap_user_filter || '') : '';
        $('fLdapAttrUsername').value = p ? (p.ldap_attr_username || '') : '';
        $('fLdapAttrEmail').value = p ? (p.ldap_attr_email || '') : '';
        $('fLdapAttrName').value = p ? (p.ldap_attr_name || '') : '';
        $('fLdapAttrGuid').value = p ? (p.ldap_attr_guid || '') : '';
        $('fLdapAnalystGroup').value = p ? (p.ldap_analyst_group || '') : '';
        $('fLdapUserGroup').value = p ? (p.ldap_user_group || '') : '';
        $('fLdapGroupFilter').value = p ? (p.ldap_group_filter || '') : '';
        $('fLdapGroupBaseDn').value = p ? (p.ldap_group_base_dn || '') : '';
        // --- CardDAV ---
        $('fCardDavUrl').value      = p ? (p.carddav_url || '') : '';
        $('fCardDavUsername').value = p ? (p.carddav_username || '') : '';
        $('fCardDavAuth').value     = p ? (p.carddav_auth || 'auto') : 'auto';
        $('cardDavTestResult').className = 'test-result';
        $('cardDavTestResult').textContent = '';
        const cdPw = $('fCardDavPassword');
        cdPw.value = '';
        if (p && p.has_carddav_password) {
            cdPw.placeholder = window.t('system.sso.secret_stored_placeholder');
            $('cardDavPasswordHint').textContent = window.t('system.sso.carddav_password_stored_hint');
        } else {
            cdPw.placeholder = '';
            $('cardDavPasswordHint').textContent = window.t('system.sso.field_carddav_password_hint');
        }
        // The address book and the group/tag choice live on carddav.php — this
        // dialog only has to get the source created and its credentials proven.

        // Directory sync fields live on provider.php, not in this dialog.
        $('fLdapTestUser').value = '';
        $('fLdapTestPass').value = '';
        const bindPw = $('fLdapBindPassword');
        bindPw.value = '';
        if (p && p.has_bind_password) {
            bindPw.placeholder = window.t('system.sso.secret_stored_placeholder');
            $('bindPasswordHint').textContent = window.t('system.sso.bind_password_stored_hint');
        } else {
            bindPw.placeholder = '';
            $('bindPasswordHint').textContent = window.t('system.sso.field_ldap_bind_password_hint');
        }
        // A brand-new LDAP provider starts from the AD preset (the common case);
        // an existing one keeps whatever is stored.
        if (!p) { const d = LDAP_PRESETS.ad; $('fLdapFilter').value = d.filter; $('fLdapAttrUsername').value = d.username;
                  $('fLdapAttrEmail').value = d.email; $('fLdapAttrName').value = d.name; $('fLdapAttrGuid').value = d.guid;
                  $('fLdapPort').value = d.port; $('fLdapGroupFilter').value = d.groupFilter; }
        syncProtocolFields();
        document.getElementById('fClientId').value = p ? p.client_id : '';
        document.getElementById('fScopes').value = p ? (p.scopes || 'openid email profile') : 'openid email profile';
        document.getElementById('fEnabled').checked = p ? !!p.enabled : true;
        document.getElementById('fAutoCreate').checked = p ? !!p.auto_create_users : false;
        document.getElementById('fAutoCreateAnalysts').checked = p ? !!p.auto_create_analysts : false;
        syncProtocolFields();   // again: which #155 fields show depends on this box
        document.getElementById('fAnalystFallbackMode').value = (p && p.analyst_fallback_mode) ? p.analyst_fallback_mode : 'confirm';
        document.getElementById('fRequireVerified').checked = p ? !!p.require_verified_email : false;
        document.getElementById('fProfileSyncMode').value = (p && p.profile_sync_mode) ? p.profile_sync_mode : 'never';
        document.getElementById('fDefaultModules').value = p ? (p.default_modules || '') : '';
        if ($('fJitCompany')) $('fJitCompany').value = (p && p.jit_company_access) ? p.jit_company_access : 'all';
        // SSO groups (3.5.0): where they come from, the two groups, the team rows,
        // and the groups seen at sign-in for the dropdowns.
        ssoSeenLoad(p ? (p.groups_seen || []) : []);
        ssoGroupClaimSet(p ? (p.oidc_group_claim || '') : '');
        ssoPickerMount($('pickAnalystGroup'), p ? (p.oidc_analyst_group || '') : '');
        ssoPickerMount($('pickAdminGroup'), p ? (p.oidc_admin_group || '') : '');
        ssoMapLoad(p ? (p.team_mappings || []) : []);
        const seen = p && p.oidc_groups_last_seen;
        $('oidcLastSeen').textContent = seen
            ? window.t('system.sso.claims_last_seen', { who: seen.who || '?', at: window.fmtDateTime ? window.fmtDateTime(seen.at) : seen.at,
                                                        groups: (seen.groups && seen.groups.length) ? seen.groups.map(ssoNameOf).join(', ') : window.t('system.sso.claims_none_sent') })
            : (p && p.oidc_group_claim ? window.t('system.sso.claims_not_yet') : '');
        ssoShowTab('connection');
        $('fPortalDomains').value = p ? (p.portal_email_domains || '') : '';
        $('fPortalShowButton').checked = p ? p.portal_show_button !== 0 : true;
        $('fAnalystShowButton').checked = p ? p.analyst_show_button !== 0 : true;
        syncPilotLink();
        const tenantSel = document.getElementById('fTenant');
        if (tenantSel) tenantSel.value = (p && p.tenant_id) ? String(p.tenant_id) : '';
        const secret = document.getElementById('fClientSecret');
        secret.value = '';
        if (p && p.has_secret) {
            secret.placeholder = window.t('system.sso.secret_stored_placeholder');
            document.getElementById('secretHint').textContent = window.t('system.sso.secret_stored_hint');
        } else {
            secret.placeholder = '';
            document.getElementById('secretHint').textContent = window.t('system.sso.field_client_secret_hint');
        }
        modal.classList.add('open');
    }
    function closeModal() { modal.classList.remove('open'); }

    document.getElementById('addProviderBtn').addEventListener('click', () => openModal(null));
    document.getElementById('cancelModalBtn').addEventListener('click', closeModal);
    modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });

    document.getElementById('providersBody').addEventListener('click', function (e) {
        // 🔴 `closest()`, not `e.target`. The buttons now contain an <svg>, so a
        // click lands on the svg — or on a <path> inside it — and never on the
        // button itself. Reading the attribute off e.target therefore returned
        // null for every click, and Edit and Delete would have stopped working
        // silently the moment the labels became icons. Nothing throws; the row
        // just ignores you.
        const editBtn = e.target.closest('[data-edit]');
        const delBtn  = e.target.closest('[data-del]');
        if (editBtn) openModal(providers.find(p => p.id == editBtn.getAttribute('data-edit')));
        if (delBtn)  deleteProvider(delBtn.getAttribute('data-del'));
    });

    // ---------- Test discovery ----------
    document.getElementById('testDiscoveryBtn').addEventListener('click', async function () {
        const issuer = document.getElementById('fIssuerUrl').value.trim();
        const box = document.getElementById('testResult');
        if (!issuer) { box.className = 'test-result err'; box.textContent = window.t('system.sso.enter_issuer'); return; }
        this.disabled = true; box.className = 'test-result'; box.textContent = '';
        try {
            const r = await fetch(API + 'system/test_oidc_discovery.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ issuer_url: issuer })
            });
            const d = await r.json();
            if (d.success) {
                box.className = 'test-result ok';
                box.textContent = window.t('system.sso.discovery_ok', { issuer: d.issuer });
            } else {
                box.className = 'test-result err';
                box.textContent = window.t('system.sso.discovery_err', { error: d.error });
            }
        } catch (e) {
            box.className = 'test-result err'; box.textContent = window.t('system.sso.request_failed');
        }
        this.disabled = false;
    });

    // ---------- Test LDAP ----------
    function ldapPayload() {
        return {
            id: $('providerId').value || 0,
            ldap_host: $('fLdapHost').value.trim(),
            ldap_port: parseInt($('fLdapPort').value, 10) || 0,
            ldap_encryption: $('fLdapEncryption').value,
            ldap_bind_dn: $('fLdapBindDn').value.trim(),
            ldap_bind_password: $('fLdapBindPassword').value,
            ldap_base_dn: $('fLdapBaseDn').value.trim(),
            ldap_user_filter: $('fLdapFilter').value.trim(),
            ldap_attr_username: $('fLdapAttrUsername').value.trim(),
            ldap_attr_email: $('fLdapAttrEmail').value.trim(),
            ldap_attr_name: $('fLdapAttrName').value.trim(),
            ldap_attr_guid: $('fLdapAttrGuid').value.trim(),
            ldap_group_base_dn: $('fLdapGroupBaseDn').value.trim(),
            ldap_group_filter: $('fLdapGroupFilter').value.trim(),
            ldap_analyst_group: $('fLdapAnalystGroup').value.trim(),
            ldap_user_group: $('fLdapUserGroup').value.trim(),
            ldap_user_group: $('fLdapUserGroup').value.trim()
        };
    }



    /**
     * Test a CardDAV address book, and fill the book picker from the answer.
     *
     * ⭐ The listing is the whole point. "Which address book?" is a DAV
     * collection path, and asking somebody to type one by hand is asking for a
     * typo they have no way to debug — the server knows the real list, so it
     * gets asked and the answer becomes the dropdown.
     */
    /* The scope picker moved to carddav.php: it needs a list of tick boxes
       and a multi-line test result, which is a page rather than a dialog. */

    $('testCardDavBtn').addEventListener('click', async function () {
        const box  = $('cardDavTestResult');
        const url  = $('fCardDavUrl').value.trim();
        if (!url) {
            box.className = 'test-result err';
            box.textContent = window.t('system.sso.carddav_url_required');
            return;
        }
        this.disabled = true;
        box.className = 'test-result';
        box.textContent = window.t('system.sso.carddav_test_running');
        try {
            const r = await fetch(API + 'system/test_carddav_connection.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    id:               document.getElementById('providerId').value || null,
                    carddav_url:      url,
                    carddav_username: $('fCardDavUsername').value.trim(),
                    carddav_password: $('fCardDavPassword').value,
                    carddav_auth:     $('fCardDavAuth').value
                })
            });
            const d = await r.json();
            box.style.whiteSpace = 'pre-line';

            if (!d.success) {
                box.className = 'test-result err';
                box.textContent = d.error || window.t('system.sso.carddav_test_failed');
                return;
            }

            // Reached the server and signed in, but nothing at that address.
            // A warning, not a tick: the credentials are fine and the URL is not.
            if (d.warning) {
                box.className = 'test-result err';
                box.textContent = d.warning;
                return;
            }

            box.className = 'test-result ok';
            let txt = d.message;
            if (d.auth_offered) {
                txt += '\n' + window.t('system.sso.carddav_test_auth', { scheme: d.auth_offered });
            }
            // In the dialog the job is only "do these credentials work" — which
            // book, and which groups inside it, are chosen on carddav.php once
            // the source exists.
            txt += '\n' + window.t('system.sso.carddav_test_next');
            box.textContent = txt;
        } catch (e) {
            box.className = 'test-result err';
            box.textContent = window.t('system.sso.carddav_test_failed') + ' ' + e.message;
        } finally {
            this.disabled = false;
        }
    });

    $('testLdapBtn').addEventListener('click', async function () {
        const box = $('ldapTestResult');
        const body = ldapPayload();
        if (!body.ldap_host || !body.ldap_base_dn) {
            box.className = 'test-result err';
            box.textContent = window.t('system.sso.ldap_required_fields');
            return;
        }
        body.test_username = $('fLdapTestUser').value.trim();
        body.test_password = $('fLdapTestPass').value;
        this.disabled = true;
        box.className = 'test-result';
        box.textContent = window.t('system.sso.ldap_test_running');
        try {
            const r = await fetch(API + 'system/test_ldap_connection.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body)
            });
            const d = await r.json();
            if (d.success) {
                let txt = d.message;
                if (d.found) {
                    txt += ' ' + window.t('system.sso.ldap_test_found', { name: d.found.name || d.found.username, email: d.found.email || '—' });
                    if (d.found.groups) {
                        txt += '\n' + window.t('system.sso.ldap_test_groups', { groups: d.found.groups.length ? d.found.groups.join(', ') : '—' });
                    }
                    if (d.found.role !== undefined) {
                        const label = d.found.role === 'analyst' ? window.t('system.sso.ldap_role_analyst')
                                    : d.found.role === 'user'   ? window.t('system.sso.ldap_role_user')
                                    : window.t('system.sso.ldap_role_none');
                        txt += '\n' + window.t('system.sso.ldap_test_role', { role: label });
                    }
                }
                // A user who authenticates but is in no group is a SUCCESSFUL bind
                // and a DENIED login — show it as a warning, not a green tick.
                box.className = (d.found && d.found.role === null) ? 'test-result err' : 'test-result ok';
                box.style.whiteSpace = 'pre-line';
                box.textContent = txt;
            } else {
                box.className = 'test-result err';
                box.textContent = d.error;
            }
        } catch (e) {
            box.className = 'test-result err';
            box.textContent = window.t('system.sso.request_failed');
        }
        this.disabled = false;
    });

    // ---------- Save provider ----------
    document.getElementById('saveProviderBtn').addEventListener('click', async function () {
        // ⚠️ `isLdap ? 'ldap' : 'oidc'` was a complete answer with two protocols
        // and is a silent bug with three — it would have saved every CardDAV
        // provider as OIDC. Read the value.
        const proto     = $('fProtocol').value;
        const isLdap    = proto === 'ldap';
        const isCardDav = proto === 'carddav';
        const payload = {
            id: document.getElementById('providerId').value || 0,
            protocol: proto,
            display_name: document.getElementById('fDisplayName').value.trim(),
            issuer_url: document.getElementById('fIssuerUrl').value.trim(),
            client_id: document.getElementById('fClientId').value.trim(),
            client_secret: document.getElementById('fClientSecret').value,
            scopes: document.getElementById('fScopes').value.trim(),
            enabled: document.getElementById('fEnabled').checked ? 1 : 0,
            auto_create_users: document.getElementById('fAutoCreate').checked ? 1 : 0,
            auto_create_analysts: document.getElementById('fAutoCreateAnalysts').checked ? 1 : 0,
            analyst_fallback_mode: document.getElementById('fAnalystFallbackMode').value || 'confirm',
            require_verified_email: document.getElementById('fRequireVerified').checked ? 1 : 0,
            profile_sync_mode: document.getElementById('fProfileSyncMode').value || 'never',
            default_modules: document.getElementById('fDefaultModules').value.trim(),
            jit_company_access: $('fJitCompany') ? $('fJitCompany').value : undefined,
            oidc_group_claim: ssoGroupClaimGet(),
            oidc_analyst_group: ssoPickerValue($('pickAnalystGroup')),
            oidc_admin_group: ssoPickerValue($('pickAdminGroup')),
            team_mappings: ssoMapCollect(),
            group_labels: ssoSeenCollect(),
            portal_email_domains: $('fPortalDomains').value,
            portal_show_button: $('fPortalShowButton').checked ? 1 : 0,
            analyst_show_button: $('fAnalystShowButton').checked ? 1 : 0,
            tenant_id: (document.getElementById('fTenant') ? (document.getElementById('fTenant').value || null) : null)
        };
        if (isLdap) Object.assign(payload, ldapPayload(), { id: payload.id });
        if (isCardDav) {
            Object.assign(payload, {
                carddav_url:         $('fCardDavUrl').value.trim(),
                carddav_username:    $('fCardDavUsername').value.trim(),
                carddav_password:    $('fCardDavPassword').value,
                carddav_auth:        $('fCardDavAuth').value
            });
        }

        if (!payload.display_name) {
            showToast(window.t('system.sso.required_fields'), 'error');
            return;
        }
        if (isLdap) {
            if (!payload.ldap_host || !payload.ldap_base_dn || !payload.ldap_user_filter) {
                showToast(window.t('system.sso.ldap_required_fields'), 'error');
                return;
            }
        } else if (isCardDav) {
            if (!payload.carddav_url) {
                showToast(window.t('system.sso.carddav_url_required'), 'error');
                return;
            }
            // ⚠️ No address-book check HERE. The dialog creates the source and
            // carddav.php chooses the book, so requiring one at creation would
            // make it impossible to create anything. The check lives on that
            // page instead — where it matters, because until a book is chosen
            // there is nothing to import from and nothing has run.
        } else if (!payload.issuer_url || !payload.client_id) {
            showToast(window.t('system.sso.required_fields'), 'error');
            return;
        }
        this.disabled = true;
        try {
            const r = await fetch(API + 'system/save_sso_provider.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const d = await r.json();
            if (d.success) {
                showToast(window.t('system.sso.provider_saved'), 'success');
                closeModal();
                loadProviders();
            } else {
                showToast(window.t('system.sso.error', { error: d.error }), 'error');
            }
        } catch (e) { showToast(window.t('system.sso.save_failed'), 'error'); }
        this.disabled = false;
    });

    // ---------- Delete provider ----------
    async function deleteProvider(id) {
        const p = providers.find(x => x.id == id);
        const msg = window.t('system.sso.delete_confirm', { name: p ? p.display_name : window.t('system.sso.delete_this') });
        // 🔴 showConfirm() takes an OPTIONS OBJECT, not a string. Passed a
        // string it read `opts.message` off it, got undefined, and rendered an
        // EMPTY dialogue — a bare "Confirm" with Cancel and OK and no question.
        // You were being asked to delete something and told nothing about what.
        //
        // ⚠️ The `: confirm(msg)` fallback DOES take a string, so the native
        // path behaved correctly the whole time and only the real dialogue was
        // broken — which is a good way for a bug to survive a long time.
        //
        // Pre-dates the icon change that made it visible: identical at v1.7.0.
        //
        // The people it imported stay (#261): as ordinary people, or as leavers if
        // that box is ticked. Said here, because deleting a source used to leave
        // them locked for good and nobody was told.
        const count = p ? (p.people_count || 0) : 0;
        let markLeft = false;
        // The "what if" (#261): everything the delete would do, in full, with the
        // keep / mark-as-left choice and a PDF - and Delete, so it is the question.
        if (window.DirectoryMaintenance && window.HTMLDialogElement) {
            const answer = await DirectoryMaintenance.previewDelete({ provider: id });
            if (!answer) return;
            return doDeleteProvider(id, answer.markLeft);
        }
        const ok = window.showConfirm
            ? await showConfirm({
                  title:    window.t('system.sso.delete'),
                  message:  msg + (count ? '\n\n' + window.t('system.sso.maint_delete_people', { n: count }) : ''),
                  okLabel:  window.t('system.sso.delete'),
                  okClass:  'danger',
                  checkbox: count ? { label: window.t('system.sso.maint_delete_mark_left'), checked: false } : undefined,
                  onConfirm: res => { markLeft = !!(res && res.checked); }
              })
            : confirm(msg);
        if (!ok) return;
        return doDeleteProvider(id, markLeft);
    }

    async function doDeleteProvider(id, markLeft) {
        try {
            const r = await fetch(API + 'system/delete_sso_provider.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id, people: markLeft ? 'left' : 'keep' })
            });
            const d = await r.json();
            if (d.success) {
                showToast(d.released ? window.t('system.sso.maint_deleted_released', { n: d.released }) : window.t('system.sso.provider_deleted'), 'success');
                loadProviders();
            }
            else showToast(window.t('system.sso.error', { error: d.error }), 'error');
        } catch (e) { showToast(window.t('system.sso.delete_failed'), 'error'); }
    }

    loadGlobal();
    loadProviders();
    </script>

    <script src="../../assets/js/mobile.js?v=106"></script>
</body>
</html>
