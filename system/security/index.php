<?php
/**
 * System - Security Settings
 * Trusted device, password policy, and account lockout configuration
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
I18n::initFromSession();
Tz::init();

$current_page = 'security';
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
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.security.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        /* System module accent (blue-grey) — shared primitives pick this up. */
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

        .security-container {
            height: calc(100vh - 48px);
            overflow-y: auto;
        }

        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */

        .settings-card {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
            margin-bottom: var(--space-6, 24px);
        }

        .settings-card h3 {
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
            color: var(--text, #333);
            margin: 0 0 var(--space-1, 4px) 0;
        }

        .settings-card .card-desc {
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #888);
            margin: 0 0 var(--space-5, 20px) 0;
            line-height: 1.5;
        }

        .setting-row {
            display: flex;
            align-items: center;
            gap: var(--space-4, 16px);
            margin-bottom: var(--space-4, 16px);
        }

        .setting-row:last-child { margin-bottom: 0; }

        .setting-label {
            flex: 1;
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #555);
        }

        .setting-label strong {
            display: block;
            color: var(--text, #333);
            margin-bottom: 2px;
        }

        .setting-input {
            width: 100px;
            padding: var(--space-2, 8px) 10px;
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
            text-align: center;
            font-family: inherit;
            background: var(--surface, #fff);
            color: var(--text, #333);
        }

        .setting-input:focus { outline: none; border-color: var(--sys-accent, #546e7a); }

        .setting-unit {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-faint, #999);
            min-width: 50px;
        }

        .save-area {
            margin-top: 30px;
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

        .btn-primary {
            background: var(--sys-accent, #546e7a);
            /* The dark accent is a LIGHT blue-grey, so the label flips dark. */
            color: var(--sys-on-accent, #fff);
        }

        /* #455a64 isn't the --sys-accent-hover light value (#37474f), so it stays
           hardcoded here and gets a dark override below. */
        .btn-primary:hover { background: #455a64; }
        .btn:disabled { opacity: 0.5; cursor: not-allowed; }

        .info-note {
            background: #f5f7fa;
            border: 1px solid var(--border, #e0e0e0);
            border-radius: var(--radius-md, 6px);
            padding: 14px var(--space-4, 16px);
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #666);
            line-height: 1.6;
            margin-top: 6px;
        }

        .info-note strong { color: var(--text, #333); }
        .info-note p { margin: 0 0 10px; }
        .info-note p:last-child { margin-bottom: 0; }

        /* Attachments card: every control sits in the same fixed-width column, so
           the dropdown and the types box are wide enough to read and the two MB
           boxes start at the same place. A password manager that inserts its own
           icon beside a box can then only nudge the unit after it, never the box. */
        .att-control { flex: 0 0 360px; display: flex; align-items: center; gap: 10px; }
        .att-control .setting-input.att-wide { width: 100%; text-align: left; }
        .att-control .setting-unit { min-width: 0; }

        /* Who may sign up, and Portal sign-ups (5.12.0) */
        .reg-domains { width: 100%; min-height: 70px; text-align: left; resize: vertical; }
        .reg-sub { margin: 18px 0 var(--space-2, 8px); font-size: var(--font-size-lg, 14px); font-weight: 600; color: var(--text, #333); }
        .reg-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); table-layout: fixed; }
        .reg-table th { text-align: left; font-weight: 600; color: var(--text-muted, #555); padding: 6px var(--space-2, 8px); border-bottom: 1px solid var(--border, #ddd); }
        .reg-table td { padding: 7px var(--space-2, 8px); border-bottom: 1px solid var(--border, #eee); color: var(--text, #333); overflow-wrap: anywhere; vertical-align: middle; }
        .reg-table .reg-dim { color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); }
        .reg-table select { width: 100%; padding: 5px 6px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px); background: var(--surface, #fff); color: var(--text, #333); font-size: var(--font-size-md, 13px); }
        .reg-actions { display: flex; gap: 6px; justify-content: flex-end; flex-wrap: wrap; }
        .reg-actions .btn { padding: 6px var(--space-3, 12px); }
        .reg-empty { color: var(--text-dim, #888); font-size: var(--font-size-md, 13px); margin: var(--space-1, 4px) 0; }
        .reg-badge { display: inline-block; padding: 1px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-sm, 12px); border: 1px solid var(--border, #ddd); }
        .reg-badge.ok { background: var(--success-bg); color: var(--success-text); border-color: var(--success-border); }
        .reg-badge.held { background: var(--warning-bg); color: var(--warning-text); border-color: var(--warning-border); }
        .reg-badge.no { background: var(--danger-bg); color: var(--danger-text); border-color: var(--danger-border); }
        .reg-scroll { overflow-x: auto; }
        @media (max-width: 700px) { .reg-table { table-layout: auto; min-width: 560px; } }
        @media (max-width: 900px) { .att-control { flex-basis: auto; width: 100%; } }

        /* ---- Dark mode: pale washes + off-token colours ---- */
        [data-theme-mode="dark"] .btn-primary:hover {
            background: var(--sys-accent-hover, #b0bec5);
        }
        [data-theme-mode="dark"] .info-note {
            background: var(--surface-2, #232830);
        }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
</head>
<body data-mobile-module="system" data-mobile-page="security">
    <?php include '../includes/header.php'; ?>

    <div class="security-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.security.title')); ?></h1>
            <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.security.subtitle')); ?></p>
        </div></div>

        <form id="securityForm">
            <!-- Self-service registration -->
            <div class="settings-card">
                <h3 id="self-registration"><?php echo htmlspecialchars(t('system.security.selfreg_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.selfreg_desc')); ?></p>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.selfreg_label')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.selfreg_hint')); ?>
                    </div>
                    <input type="checkbox" id="selfServiceRegistration" style="width:22px;height:22px;cursor:pointer;">
                </div>
                <!-- Who may sign up (5.12.0) - includes/portal_registration.php -->
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.reg_domains_label')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.reg_domains_hint')); ?>
                    </div>
                    <div class="att-control">
                        <textarea class="setting-input reg-domains" id="regDomains" spellcheck="false" placeholder="example.com"></textarea>
                    </div>
                </div>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.reg_company_label')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.reg_company_hint')); ?>
                    </div>
                    <input type="checkbox" id="regCompanyDomains" style="width:22px;height:22px;cursor:pointer;">
                </div>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.reg_unapproved_label')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.reg_unapproved_hint')); ?>
                    </div>
                    <div class="att-control">
                        <select class="setting-input att-wide" id="regUnapproved">
                            <option value="pending"><?php echo htmlspecialchars(t('system.security.reg_unapproved_pending')); ?></option>
                            <option value="refuse"><?php echo htmlspecialchars(t('system.security.reg_unapproved_refuse')); ?></option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Portal sign-ups waiting, and the record (5.12.0) -->
            <div class="settings-card">
                <h3 id="portal-registrations"><?php echo htmlspecialchars(t('system.security.reg_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.reg_desc')); ?></p>
                <div class="reg-sub"><?php echo htmlspecialchars(t('system.security.reg_pending_heading')); ?></div>
                <div class="reg-scroll" id="regPending"><p class="reg-empty"><?php echo htmlspecialchars(t('system.security.reg_loading')); ?></p></div>
                <div class="reg-sub"><?php echo htmlspecialchars(t('system.security.reg_recent_heading')); ?></div>
                <div class="reg-scroll" id="regRecent"><p class="reg-empty"><?php echo htmlspecialchars(t('system.security.reg_loading')); ?></p></div>
            </div>

            <!-- Trusted Device -->
            <div class="settings-card">
                <h3 id="trusted-devices"><?php echo htmlspecialchars(t('system.security.trusted_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.trusted_desc')); ?></p>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.trust_duration')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.trust_duration_hint')); ?>
                    </div>
                    <input type="number" class="setting-input" id="trustedDeviceDays" min="0" max="365" value="0">
                    <span class="setting-unit"><?php echo htmlspecialchars(t('system.security.unit_days')); ?></span>
                </div>
            </div>

            <!-- Keep me signed in (GH #443) -->
            <div class="settings-card">
                <h3 id="keep-signed-in"><?php echo htmlspecialchars(t('system.security.keep_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.keep_desc')); ?></p>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.keep_label')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.keep_hint')); ?>
                    </div>
                    <select class="setting-input att-wide" id="keepSignedInDays">
                        <option value="0"><?php echo htmlspecialchars(t('system.security.keep_off')); ?></option>
                        <?php foreach ([1, 7, 14, 30] as $kd): ?>
                        <option value="<?php echo $kd; ?>"><?php echo htmlspecialchars(t($kd === 1 ? 'system.security.keep_one_day' : 'system.security.keep_days', ['days' => $kd])); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Password Policy -->
            <div class="settings-card">
                <h3 id="passwords"><?php echo htmlspecialchars(t('system.security.password_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.password_desc')); ?></p>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.password_expiry')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.password_expiry_hint')); ?>
                    </div>
                    <input type="number" class="setting-input" id="passwordExpiryDays" min="0" max="365" value="0">
                    <span class="setting-unit"><?php echo htmlspecialchars(t('system.security.unit_days')); ?></span>
                </div>
            </div>

            <!-- Account Lockout -->
            <div class="settings-card">
                <h3 id="lockout"><?php echo htmlspecialchars(t('system.security.lockout_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.lockout_desc')); ?></p>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.max_attempts')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.max_attempts_hint')); ?>
                    </div>
                    <input type="number" class="setting-input" id="maxFailedLogins" min="0" max="20" value="0">
                    <span class="setting-unit"><?php echo htmlspecialchars(t('system.security.unit_attempts')); ?></span>
                </div>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.lockout_duration')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.lockout_duration_hint')); ?>
                    </div>
                    <input type="number" class="setting-input" id="lockoutDuration" min="1" max="1440" value="30">
                    <span class="setting-unit"><?php echo htmlspecialchars(t('system.security.unit_minutes')); ?></span>
                </div>
            </div>

            <!-- IP Ban -->
            <div class="settings-card">
                <h3 id="ip-bans"><?php echo htmlspecialchars(t('system.security.ipban_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.ipban_desc')); ?></p>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.first_ban')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.first_ban_hint')); ?>
                    </div>
                    <?php /* value="0", not 5: this is what shows before loadSettings() replaces
                             it, and it must not claim protection that may not be configured. */ ?>
                    <input type="number" class="setting-input" id="maxIpAttempts" min="0" max="20" value="0">
                    <span class="setting-unit"><?php echo htmlspecialchars(t('system.security.unit_attempts')); ?></span>
                </div>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.min_threshold')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.min_threshold_hint')); ?>
                    </div>
<?php /* min="0", not min="1": 0 is what the login code reads as "off", and it is what
     this box shows when the setting is genuinely absent. With min="1" the browser
     refused to submit the form in exactly that state — the one case an administrator
     most needs to be able to save from. Spotted by Erlend Volden. */ ?>
                    <input type="number" class="setting-input" id="minIpAttempts" min="0" max="10" value="0">
                    <span class="setting-unit"><?php echo htmlspecialchars(t('system.security.unit_attempts')); ?></span>
                </div>
                <div class="info-note">
                    <strong><?php echo htmlspecialchars(t('system.security.ipban_example_strong')); ?></strong> <?php echo htmlspecialchars(t('system.security.ipban_example_text')); ?>
                </div>
            </div>

            <!-- Attachments -->
            <div class="settings-card">
                <h3 id="attachments"><?php echo htmlspecialchars(t('system.security.attachments_heading')); ?></h3>
                <p class="card-desc"><?php echo htmlspecialchars(t('system.security.attachments_desc')); ?></p>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.rejected_behaviour')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.rejected_behaviour_hint')); ?>
                    </div>
                    <div class="att-control">
                        <select class="setting-input att-wide" id="attachmentRejectedBehaviour">
                            <option value="store"><?php echo htmlspecialchars(t('system.security.rejected_store')); ?></option>
                            <option value="drop"><?php echo htmlspecialchars(t('system.security.rejected_drop')); ?></option>
                        </select>
                    </div>
                </div>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.allowed_extensions')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.allowed_extensions_hint')); ?>
                    </div>
                    <div class="att-control">
                        <input type="text" class="setting-input att-wide" id="attachmentAllowedExtensions" autocomplete="off"
                               placeholder="<?php echo htmlspecialchars(t('system.security.allowed_extensions_ph')); ?>">
                    </div>
                </div>
                <?php
                    // Size limits (GH #170). PHP's own limits are shown beside them:
                    // a file PHP refuses never reaches FreeITSM, whatever is set here.
                    require_once __DIR__ . '/../../includes/attachment_limits.php';
                    $phpLim = phpUploadLimits();
                    $phpMb = fn($b) => $b < 0 ? t('system.security.php_unlimited') : oversizeMbWords((int)$b);
                    $browserCap = min($phpLim['upload_max_filesize'] < 0 ? PHP_INT_MAX : $phpLim['upload_max_filesize'],
                                      $phpLim['post_max_size'] <= 0 ? PHP_INT_MAX : $phpLim['post_max_size']);
                ?>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.max_attachment')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.max_attachment_hint')); ?>
                    </div>
                    <div class="att-control">
                        <input type="number" class="setting-input" id="attachmentMaxMb" min="1" max="102400" placeholder="10"
                               autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" data-form-type="other">
                        <span class="setting-unit">MB</span>
                    </div>
                </div>
                <div class="setting-row">
                    <div class="setting-label">
                        <strong><?php echo htmlspecialchars(t('system.security.max_total')); ?></strong>
                        <?php echo htmlspecialchars(t('system.security.max_total_hint')); ?>
                    </div>
                    <div class="att-control">
                        <input type="number" class="setting-input" id="attachmentMaxTotalMb" min="0" max="102400" placeholder="0"
                               autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" data-form-type="other">
                        <span class="setting-unit">MB</span>
                    </div>
                </div>
                <div class="info-note" id="phpLimitsNote" data-browser-cap="<?php echo $browserCap === PHP_INT_MAX ? 0 : (int)$browserCap; ?>">
                    <p><?php echo htmlspecialchars(t('system.security.allowed_extensions_note')); ?></p>
                    <p><?php echo htmlspecialchars(t('system.security.rejected_note')); ?></p>
                    <p><?php echo htmlspecialchars(t('system.security.php_limits', [
                        'upload' => $phpMb($phpLim['upload_max_filesize']),
                        'post'   => $phpMb($phpLim['post_max_size']),
                        'memory' => $phpMb($phpLim['memory_limit']),
                    ])); ?></p>
                    <p id="phpLimitsWarn" style="display:none;color:var(--danger-text);font-weight:600;"><?php echo htmlspecialchars(t('system.security.php_limits_warn')); ?></p>
                    <p><?php echo t('system.security.oversize_signpost', ['link' => '<a href="' . htmlspecialchars(BASE_URL) . 'tickets/settings/?tab=mailboxes#oversize">' . htmlspecialchars(t('system.security.oversize_signpost_link')) . '</a>']); ?></p>
                </div>
            </div>

            <div class="save-area">
                <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('system.security.save')); ?></button>
            </div>
        </form>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>
    const API_BASE = '<?php echo $path_prefix; ?>api/settings/';

    async function loadSettings() {
        try {
            const resp = await fetch(API_BASE + 'get_system_settings.php');
            const data = await resp.json();
            if (data.success) {
                const s = data.settings;
                document.getElementById('selfServiceRegistration').checked = (s.self_service_registration_enabled === '1');
                // 5.12.0 - the same defaults portalRegistrationSettings() reads when a value is missing.
                document.getElementById('regDomains').value = s.self_service_registration_domains || '';
                document.getElementById('regCompanyDomains').checked = (s.self_service_registration_company_domains !== '0');
                document.getElementById('regUnapproved').value = (s.self_service_registration_unapproved === 'refuse') ? 'refuse' : 'pending';
                // ⚠️ These used to read `s.max_ip_attempts || '5'` and `|| '2'`. Nothing
                // seeded those settings, so on a fresh install the boxes showed 5 and 2
                // while the login code read the missing values as 0 and treated 0 as
                // "off". An administrator opening this page saw brute-force protection
                // configured and reasonably concluded it was on. It wasn't, unless they
                // happened to press Save. A screen that overstates protection is worse
                // than one that shows it switched off.
                //
                // Database Verify now seeds real values, so these normally just show
                // what is stored. Where a value is genuinely absent the box shows 0,
                // which is what the login code will actually do.
                const shown = (v, ifMissing) => (v === undefined || v === null || v === '') ? ifMissing : v;
                document.getElementById('trustedDeviceDays').value  = shown(s.trusted_device_days, '0');
                // GH #443: anything not on the list reads as Off, as keepSignedInDays() does.
                const keep = String(shown(s.keep_signed_in_days, '0'));
                document.getElementById('keepSignedInDays').value = ['0', '1', '7', '14', '30'].includes(keep) ? keep : '0';
                document.getElementById('passwordExpiryDays').value = shown(s.password_expiry_days, '0');
                document.getElementById('maxFailedLogins').value    = shown(s.max_failed_logins, '0');
                document.getElementById('maxIpAttempts').value      = shown(s.max_ip_attempts, '0');
                document.getElementById('minIpAttempts').value      = shown(s.min_ip_attempts, '0');
                // A duration is not an on/off switch — 30 is a real default, not a claim
                // that anything is enabled, and it only applies once the count above is
                // greater than zero.
                document.getElementById('lockoutDuration').value    = shown(s.lockout_duration_minutes, '30');
                document.getElementById('attachmentRejectedBehaviour').value = s.attachment_rejected_behaviour || 'store';
                // Empty is a real, meaningful value here ("everything we consider safe"),
                // so it must NOT fall back to a placeholder list the way the numbers above do.
                document.getElementById('attachmentAllowedExtensions').value = s.attachment_allowed_extensions || '';
                document.getElementById('attachmentMaxMb').value = s.attachment_max_mb || '10';
                document.getElementById('attachmentMaxTotalMb').value = s.attachment_max_total_mb || '0';
                checkPhpLimits();
            }
        } catch (e) {
            console.error('Failed to load settings', e);
        }
    }

    document.getElementById('securityForm').addEventListener('submit', async function(e) {
        e.preventDefault();
        const btn = this.querySelector('button[type="submit"]');
        btn.disabled = true;

        const settings = {
            self_service_registration_enabled: document.getElementById('selfServiceRegistration').checked ? '1' : '0',
            self_service_registration_domains: document.getElementById('regDomains').value.trim(),
            self_service_registration_company_domains: document.getElementById('regCompanyDomains').checked ? '1' : '0',
            self_service_registration_unapproved: document.getElementById('regUnapproved').value,
            trusted_device_days: document.getElementById('trustedDeviceDays').value,
            keep_signed_in_days: document.getElementById('keepSignedInDays').value,
            password_expiry_days: document.getElementById('passwordExpiryDays').value,
            max_failed_logins: document.getElementById('maxFailedLogins').value,
            lockout_duration_minutes: document.getElementById('lockoutDuration').value,
            max_ip_attempts: document.getElementById('maxIpAttempts').value,
            min_ip_attempts: document.getElementById('minIpAttempts').value,
            attachment_rejected_behaviour: document.getElementById('attachmentRejectedBehaviour').value,
            attachment_allowed_extensions: document.getElementById('attachmentAllowedExtensions').value.trim(),
            attachment_max_mb: String(Math.max(1, parseInt(document.getElementById('attachmentMaxMb').value, 10) || 10)),
            attachment_max_total_mb: String(Math.max(0, parseInt(document.getElementById('attachmentMaxTotalMb').value, 10) || 0))
        };

        try {
            const resp = await fetch(API_BASE + 'save_system_settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ settings: settings })
            });
            const data = await resp.json();
            if (data.success) {
                showToast(window.t('system.security.saved'), 'success');
            } else {
                showToast(window.t('system.security.error', { error: data.error }), 'error');
            }
        } catch (e) {
            showToast(window.t('system.security.save_failed'), 'error');
        }

        btn.disabled = false;
    });

    // Warn when the limit is above what PHP accepts from a browser - those
    // uploads would be refused before FreeITSM sees them (GH #170).
    function checkPhpLimits() {
        const cap = parseInt(document.getElementById('phpLimitsNote').dataset.browserCap, 10) || 0;
        const mb = parseInt(document.getElementById('attachmentMaxMb').value, 10) || 0;
        document.getElementById('phpLimitsWarn').style.display = (cap > 0 && mb * 1048576 > cap) ? '' : 'none';
    }
    document.getElementById('attachmentMaxMb').addEventListener('input', checkPhpLimits);

    loadSettings();

    // ---- Portal sign-ups (5.12.0): api/system/portal_registrations.php ----
    const REG_API = '<?php echo $path_prefix; ?>api/system/portal_registrations.php';
    function regEsc(v) {
        if (v === null || v === undefined) return '';
        const d = document.createElement('div');
        d.textContent = String(v);
        return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function regWhen(utc) { return utc ? (window.fmtDateTime ? window.fmtDateTime(utc) : utc) : ''; }   // stored UTC; parseUTCDate() reads it as such
    const REG_OUTCOME = { approved: 'ok', pending: 'held', refused: 'no', throttled: 'no' };
    let regCompanies = null;

    async function loadRegistrations() {
        const pendEl = document.getElementById('regPending'), recEl = document.getElementById('regRecent');
        let data;
        try { data = await (await fetch(REG_API)).json(); } catch (e) { data = { success: false }; }
        if (!data.success) {
            pendEl.innerHTML = '<p class="reg-empty">' + regEsc(data.error || window.t('system.security.reg_load_failed')) + '</p>';
            recEl.innerHTML = '';
            return;
        }
        regCompanies = data.companies;
        if (!data.pending.length) {
            pendEl.innerHTML = '<p class="reg-empty">' + regEsc(window.t('system.security.reg_pending_none')) + '</p>';
        } else {
            const co = regCompanies ? '<th style="width:22%">' + regEsc(window.t('system.security.reg_col_company')) + '</th>' : '';
            pendEl.innerHTML = '<table class="reg-table"><thead><tr>'
                + '<th>' + regEsc(window.t('system.security.reg_col_person')) + '</th>'
                + '<th style="width:22%">' + regEsc(window.t('system.security.reg_col_asked')) + '</th>' + co
                + '<th style="width:190px"></th></tr></thead><tbody>'
                + data.pending.map(p => '<tr data-user="' + p.id + '">'
                    + '<td>' + regEsc(p.display_name || p.email) + '<div class="reg-dim">' + regEsc(p.email) + '</div></td>'
                    + '<td>' + regEsc(regWhen(p.asked_at)) + '<div class="reg-dim">' + regEsc(p.ip_address)
                        + (p.route === 'reset' ? ' - ' + regEsc(window.t('system.security.reg_route_reset')) : '') + '</div></td>'
                    + (regCompanies ? '<td><select data-company><option value="">' + regEsc(window.t('system.security.reg_company_none')) + '</option>'
                        + regCompanies.map(c => '<option value="' + c.id + '"' + (c.id === p.tenant_id ? ' selected' : '') + '>' + regEsc(c.name) + '</option>').join('')
                        + '</select></td>' : '')
                    + '<td><div class="reg-actions">'
                        + '<button type="button" class="btn btn-primary" data-decide="approved">' + regEsc(window.t('system.security.reg_approve')) + '</button>'
                        + '<button type="button" class="btn btn-secondary" data-decide="declined">' + regEsc(window.t('system.security.reg_decline')) + '</button>'
                    + '</div></td></tr>').join('')
                + '</tbody></table>';
        }
        if (!data.recent.length) {
            recEl.innerHTML = '<p class="reg-empty">' + regEsc(window.t('system.security.reg_recent_none')) + '</p>';
        } else {
            recEl.innerHTML = '<table class="reg-table"><thead><tr>'
                + '<th style="width:20%">' + regEsc(window.t('system.security.reg_col_when')) + '</th>'
                + '<th>' + regEsc(window.t('system.security.reg_col_person')) + '</th>'
                + '<th style="width:18%">' + regEsc(window.t('system.security.reg_col_from')) + '</th>'
                + '<th style="width:28%">' + regEsc(window.t('system.security.reg_col_outcome')) + '</th></tr></thead><tbody>'
                + data.recent.map(r => {
                    const decided = r.decision
                        ? '<div class="reg-dim">' + regEsc(window.t('system.security.reg_decided_' + r.decision, { who: r.decided_by_name || '?', when: regWhen(r.decided_at) })) + '</div>' : '';
                    return '<tr><td>' + regEsc(regWhen(r.created_at)) + '</td>'
                        + '<td>' + regEsc(r.display_name || r.email) + (r.display_name ? '<div class="reg-dim">' + regEsc(r.email) + '</div>' : '') + '</td>'
                        + '<td title="' + regEsc(r.user_agent) + '">' + regEsc(r.ip_address) + '<div class="reg-dim">' + regEsc(window.t('system.security.reg_route_' + r.route)) + '</div></td>'
                        + '<td><span class="reg-badge ' + (REG_OUTCOME[r.outcome] || '') + '">' + regEsc(window.t('system.security.reg_outcome_' + r.outcome)) + '</span>'
                        + (r.reason ? '<div class="reg-dim">' + regEsc(window.t('system.security.reg_reason_' + r.reason)) + '</div>' : '') + decided + '</td></tr>';
                }).join('')
                + '</tbody></table>';
        }
    }

    document.getElementById('regPending').addEventListener('click', async function (e) {
        const btn = e.target.closest('[data-decide]');
        if (!btn) return;
        const row = btn.closest('tr');
        const sel = row.querySelector('[data-company]');
        const body = { user_id: parseInt(row.dataset.user, 10), decision: btn.dataset.decide };
        if (body.decision === 'approved' && sel && sel.value) body.tenant_id = parseInt(sel.value, 10);
        row.querySelectorAll('button').forEach(b => b.disabled = true);
        try {
            const data = await (await fetch(REG_API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();
            if (data.success) {
                showToast(window.t(body.decision === 'approved' ? 'system.security.reg_approved_toast' : 'system.security.reg_declined_toast'), 'success');
            } else {
                showToast(data.error || window.t('system.security.reg_save_failed'), 'error');
            }
        } catch (err) {
            showToast(window.t('system.security.reg_save_failed'), 'error');
        }
        loadRegistrations();
    });

    loadRegistrations();
    </script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
