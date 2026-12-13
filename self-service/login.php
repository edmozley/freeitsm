<?php
/**
 * Self-Service Portal Login Page
 */
session_start();

// Already logged in - redirect to dashboard
/* …unless an administrator is previewing this page — see auth/login.php for
   why that exemption exists. */
if (isset($_SESSION['ss_user_id']) && !(isset($_GET['preview']) && !empty($_SESSION['is_admin']))) {
    header('Location: index.php');
    exit;
}

require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/branding.php';   // the organisation's logo (GH #87)

/* The portal sign-in screen's appearance. Same rules as the analyst one:
   read from the database, validated in includes/branding.php, never taken
   from the request. ?nobranding=1 is the same safety valve. */
$brandNone    = isset($_GET['nobranding']);
$brandPreview = isset($_GET['preview']) && !empty($_SESSION['is_admin']);
$brand        = $brandNone ? null : brandingLoginDesign(null, 'portal');
$brandLogo    = $brandNone ? ((defined('BASE_URL') ? BASE_URL : '/') . BRANDING_DEFAULT_LOGO) : brandingLogoUrl();
require_once '../includes/tenancy.php';
require_once '../includes/i18n.php';
I18n::initFromSession();

$translationNamespaces = ['common', 'self-service'];

// An SSO sign-in attempt that failed bounces back here with a message.
$sso_error = $_SESSION['sso_error'] ?? null;
unset($_SESSION['sso_error']);

// Only offer "create an account" if an admin has enabled self-registration.
require_once '../includes/self_service.php';
$ssRegistrationEnabled = false;
try { $ssRegistrationEnabled = selfServiceRegistrationEnabled(connectToDatabase()); } catch (Exception $e) {}

// Work out SSO / local availability for the email-first router (mirrors the
// analyst login). At N=1 with SSO off this all collapses to the local form.
$ssoProviders = [];
$ssoOn = false; $localOn = true; $multiTenant = false;
try {
    $ssoConn = connectToDatabase();
    $cfg = [];
    foreach ($ssoConn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('sso_enabled','local_login_enabled')") as $r) {
        $cfg[$r['setting_key']] = $r['setting_value'];
    }
    $ssoOn   = ($cfg['sso_enabled'] ?? '0') === '1';
    $localOn = ($cfg['local_login_enabled'] ?? '1') !== '0';
    if ($ssoOn) {
        // Only GLOBAL providers are shown up front, on every install. A
        // company-owned provider is never listed — on a multi-tenant install the
        // email-first router reveals only the requester's own company's IdP(s).
        // A global one leaks nothing: the analyst login already shows it (GH #156).
        // protocol='oidc' ONLY — an LDAP provider has no button and nothing to
        // redirect to. Directory users type their password into the ordinary
        // form and api/self-service/login.php checks it by bind, so LDAP never
        // needs a button; it only changes what the first field will accept.
        //
        // GH #147: a provider can hide its button here (portal_show_button = 0)
        // for an email-box-only page, and can claim email domains so the box
        // sends those addresses straight to it. Both columns only once Database
        // Verification has added them.
        require_once '../includes/sso_identity.php';
        $portalRouting = ssoPortalRoutingColumnsReady($ssoConn);
        $ssoProviders = $ssoConn->query("SELECT id, display_name FROM auth_providers WHERE enabled = 1 AND tenant_id IS NULL AND protocol = 'oidc'"
            . ($portalRouting ? ' AND portal_show_button = 1' : '')
            . " ORDER BY sort_order, display_name")->fetchAll(PDO::FETCH_ASSOC);
        // 🔑 With every button hidden the list above is empty, and the email box
        // must still appear: it routes people on a listed domain, and people
        // already linked to a provider. Hiding a button must never switch the
        // router off.
        $routerNeeded = $portalRouting && (int)$ssoConn->query(
            "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'oidc'
                AND (tenant_id IS NULL OR (portal_email_domains IS NOT NULL AND portal_email_domains <> ''))"
        )->fetchColumn() > 0;
    }
    $multiTenant = isMultiTenant($ssoConn);

    // Is ANY directory available to the portal (global or company-owned)? This
    // only decides the first field's type and label. `type="email"` would have
    // the browser refuse a bare username outright — and a username is the whole
    // point for staff who were never given a mailbox.
    $hasLdap = (int)$ssoConn->query(
        "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'ldap'"
    )->fetchColumn() > 0;
} catch (Exception $e) { $ssoProviders = []; $hasLdap = false; }
$hasLdap = $hasLdap ?? false;
// On a multi-tenant install the router is active whenever SSO is on (companies
// own their own providers, resolved per-email — there may be no global ones).
// It also stays active when buttons are hidden (GH #147), see $routerNeeded.
$routerNeeded = $routerNeeded ?? false;
$ssoActive = $ssoOn && ($multiTenant || !empty($ssoProviders) || $routerNeeded);
// Break-glass: ?local=1 always reveals the local form, even when local login is "off".
$forceLocal   = isset($_GET['local']);
$localAllowed = $localOn || $forceLocal;
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(t('self-service.login.title')); ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            /* The default IS the gradient this page already used. */
            background: var(--login-bg, linear-gradient(135deg, #667eea 0%, #764ba2 100%));
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        /* ---- branding designer hooks (#1427) ---- */
        body::before {
            content: '';
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, var(--login-dim, 0));
            pointer-events: none;
            z-index: 0;
        }
        .login-strip {
            position: fixed;
            left: 0;
            right: 0;
            z-index: 5;
            padding: 10px var(--space-4, 16px);
            text-align: center;
            font-size: var(--font-size-lg, 14px);
            line-height: 1.4;
        }
        .login-strip-banner { background: var(--login-banner-bg, #111827); color: var(--login-banner-fg, #fff); font-weight: 600; }
        .login-strip-banner[data-at="top"]    { top: 0; }
        .login-strip-banner[data-at="bottom"] { bottom: 0; }
        .login-strip-footer {
            bottom: 0;
            color: var(--login-footer-fg, #fff);
            text-shadow: 0 1px 3px rgba(0, 0, 0, 0.45);
            font-size: var(--font-size-md, 13px);
        }
        /* …and they must not sit on top of each other. */
        body:has(.login-strip-banner[data-at="bottom"]) .login-strip-footer { bottom: 42px; }
        /* Inside .login-header, straight under the h1 - so no negative margin
           here. The -14px copied from the analyst login (where the tagline sits
           OUTSIDE the header) pulled it up into the heading (GH #150). */
        .login-header .login-tagline { margin: 0 0 6px; color: #555; font-size: var(--font-size-lg, 14px); }
        body[data-logo-pos="hidden"] .login-header img,
        body[data-logo-pos="hidden"] .company-logo { display: none; }
        body[data-form-pos="left"]  .login-container { margin-right: auto; margin-left: 6vw; }
        body[data-form-pos="right"] .login-container { margin-left: auto; margin-right: 6vw; }
        body[data-card="glass"] .login-container {
            background: rgba(255, 255, 255, 0.82);
            backdrop-filter: blur(14px);
            border: 1px solid rgba(255, 255, 255, 0.5);
        }
        body[data-card="flat"] .login-container { box-shadow: none; border: 1px solid rgba(0, 0, 0, 0.12); }
        .login-container {
            background: var(--surface, #fff);
            padding: 40px;
            border-radius: var(--radius-xl, 10px);
            box-shadow: var(--shadow-3, 0 10px 40px rgba(0, 0, 0, 0.2));
            /* Full width less a margin each side, so on a phone the card never
               touches the screen edges. */
            width: calc(100% - 2 * var(--space-5, 20px));
            max-width: 400px;
        }
        /* On a phone the 40px padding leaves the fields a narrow column. */
        @media (max-width: 480px) {
            .login-container { padding: var(--space-6, 24px) var(--space-5, 20px); }
        }
        .login-header {
            text-align: center;
            margin-bottom: 30px;
        }
        .login-header img {
            /* 🔴 This was a hardcoded 250px, so the designer's logo size did
               NOTHING on this screen — the control was offered on all three
               tabs and only ever worked on the analyst one. Found while adding
               the height setting.
               Both settings are MAXIMA and the logo keeps its own proportions.
               `min(…, 100%)` is the phone guarantee: the card is 400px wide but
               only ~296px of that is usable on a 360px screen once its padding
               is taken off — and this logo is REPLACEABLE, so a customer's own
               600px file must not push the card wider than the phone. Cap it
               rather than trust the file. */
            width: auto;
            height: auto;
            max-width: min(var(--login-logo-size, 250px), 100%);
            max-height: var(--login-logo-height, none);
            margin-bottom: 25px;
        }
        .login-header h1 {
            color: #333;
            font-size: var(--font-size-4xl, 24px);
            margin-bottom: 6px;
        }
        .login-header p {
            color: #888;
            font-size: var(--font-size-lg, 14px);
        }
        .form-group {
            margin-bottom: var(--space-5, 20px);
        }
        .form-group label {
            display: block;
            margin-bottom: var(--space-2, 8px);
            color: #333;
            font-weight: 500;
        }
        .form-group input {
            width: 100%;
            padding: var(--space-3, 12px);
            border: 1px solid #ddd;
            border-radius: 5px;
            /* ⚠️ 16px, and NOT behind a `max-width` media query.
               iOS zooms the page in on any field it renders below 16px, and
               then leaves it zoomed. This is the first page a requester ever
               sees, so it is the worst place for that.
               The gate is deliberately absent: the zoom depends on the DEVICE,
               not on the viewport width, and an iPhone held sideways reports
               844px — wider than any phone breakpoint we use — so a width-gated
               rule would miss exactly the case where the field is hardest to
               read. Both fields on this page (email and password) come through
               this one rule. */
            font-size: var(--font-size-xl, 16px);
            transition: border-color 0.3s;
        }
        .form-group input:focus {
            outline: none;
            border-color: #667eea;
        }
        .error-message {
            background: #fee;
            color: #c33;
            padding: var(--space-3, 12px);
            border-radius: 5px;
            margin-bottom: var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
            border-left: 4px solid #c33;
            display: none;
        }
        .login-button {
            width: 100%;
            padding: var(--space-3, 12px);
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 5px;
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s;
        }
        .login-button:hover { transform: translateY(-2px); }
        .login-button:active { transform: translateY(0); }
        .login-button:disabled { opacity: 0.7; cursor: not-allowed; transform: none; }
        .login-links {
            text-align: center;
            margin-top: var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
        }
        .login-links a {
            color: #667eea;
            text-decoration: none;
        }
        .login-links a:hover { text-decoration: underline; }
        /* "Powered by FreeITSM" - very faint and small, the last line inside the
           card (Ed). currentColor + opacity, so it suits a dark card too. */
        .powered-by { margin-top: 14px; text-align: center; font-size: var(--font-size-xs, 11px); letter-spacing: .3px; opacity: .38; }
        .powered-by a { color: inherit; text-decoration: none; }
        .powered-by a:hover { text-decoration: underline; }
        .login-links .divider {
            color: #ccc;
            margin: 0 var(--space-2, 8px);
        }

        /* MFA challenge */
        .mfa-section { display: none; }
        .mfa-section.active { display: block; }
        .mfa-icon {
            text-align: center;
            margin-bottom: var(--space-4, 16px);
        }
        .mfa-icon svg { color: #667eea; }
        .mfa-desc {
            text-align: center;
            color: #666;
            font-size: var(--font-size-lg, 14px);
            margin-bottom: var(--space-5, 20px);
        }
        .otp-input {
            font-size: var(--font-size-4xl, 24px) !important;
            letter-spacing: 8px;
            text-align: center;
            font-family: 'Consolas', monospace;
        }
        .mfa-back {
            text-align: center;
            margin-top: var(--space-4, 16px);
        }
        .mfa-back a {
            color: #667eea;
            text-decoration: none;
            font-size: var(--font-size-md, 13px);
            cursor: pointer;
        }
        .mfa-back a:hover { text-decoration: underline; }

        /* Email-first SSO router */
        .sso-divider {
            display: flex; align-items: center; gap: 10px;
            margin: var(--space-5, 20px) 0 14px; color: #9aa; font-size: var(--font-size-sm, 12px);
        }
        .sso-divider span { flex: 1; height: 1px; background: #ddd; }
        .sso-provider-btn {
            display: block; text-align: center; padding: 11px; margin-bottom: var(--space-2, 8px);
            border: 1px solid #cfd8dc; border-radius: var(--radius-md, 6px); color: #37474f;
            text-decoration: none; font-weight: 600; font-size: var(--font-size-lg, 14px); background: #fff;
        }
        .sso-provider-btn:hover { background: #f7f9fa; }
        .ss-text-link {
            display: block; text-align: center; margin-top: 14px;
            color: #999; text-decoration: none; font-size: var(--font-size-md, 13px); cursor: pointer;
        }
        .ss-text-link:hover { color: #666; }
    </style>
</head>
<body<?php if ($brand): ?> data-form-pos="<?php echo htmlspecialchars($brand['form_position']); ?>" data-card="<?php echo htmlspecialchars($brand['card_style']); ?>" data-logo-pos="<?php echo htmlspecialchars($brand['logo_position']); ?>" style="<?php echo htmlspecialchars(brandingLoginCss($brand)); ?>"<?php endif; ?>>
<?php if ($brand && $brand['banner_position'] !== 'off' && $brand['banner_text'] !== ''): ?>
    <div class="login-strip login-strip-banner" data-at="<?php echo htmlspecialchars($brand['banner_position']); ?>"><?php echo htmlspecialchars($brand['banner_text']); ?></div>
<?php endif; ?>
    <div class="login-container">
        <div class="login-header">
            <img src="<?php echo htmlspecialchars(brandingLogoUrl()); ?>" alt="Company Logo">
            <h1><?php echo htmlspecialchars($brand && $brand['heading'] !== '' ? $brand['heading'] : t('self-service.login.heading')); ?></h1>
            <?php /* GH #150. Tagline 1 under the heading; Tagline 2 takes the
                     place of "Sign in to view your tickets", which stays as the
                     default when it is empty. Both always printed so the branding
                     preview fills in these elements instead of guessing. */
                  $tag1 = $brand['subheading'] ?? '';
                  $tag2 = $brand['subheading2'] ?? ''; ?>
            <p class="login-tagline" data-tagline="1"<?php echo $tag1 === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($tag1); ?></p>
            <p id="loginSubtitle" data-tagline="2" data-default="<?php echo htmlspecialchars(t('self-service.login.subtitle')); ?>"><?php echo htmlspecialchars($tag2 !== '' ? $tag2 : t('self-service.login.subtitle')); ?></p>
        </div>

        <div class="error-message" id="errorMsg"<?php if ($sso_error): ?> style="display:block;"<?php endif; ?>><?php echo $sso_error ? htmlspecialchars($sso_error) : ''; ?></div>

        <!-- Login Form -->
        <div id="loginSection">
            <form id="loginForm" onsubmit="return handleLogin(event)" autocomplete="off">
                <div class="form-group">
                    <label for="email"><?php echo htmlspecialchars(t($hasLdap ? 'self-service.login.identifier' : 'self-service.login.email')); ?></label>
                    <?php /* text, not email, once a directory exists: staff with no mailbox sign in
                             with the username their directory knows them by, and the browser's own
                             email validation would refuse to submit it. */ ?>
                    <input type="<?php echo $hasLdap ? 'text' : 'email'; ?>" id="email" required <?php echo $brandPreview ? '' : 'autofocus'; /* TRAP: a focused field in System -> Branding's preview scrolls that page */ ?> autocomplete="off">
                </div>
                <div class="form-group" id="passwordGroup"<?php if ($ssoActive): ?> style="display:none;"<?php endif; ?>>
                    <label for="password"><?php echo htmlspecialchars(t('self-service.login.password')); ?></label>
                    <input type="password" id="password" autocomplete="off">
                </div>
                <?php if ($ssoActive): ?>
                    <button type="button" class="login-button" id="continueBtn"><?php echo htmlspecialchars(t('self-service.login.continue')); ?></button>
                <?php endif; ?>
                <button type="submit" class="login-button" id="loginBtn"<?php if ($ssoActive): ?> style="display:none;"<?php endif; ?>><?php echo htmlspecialchars(t('self-service.login.sign_in')); ?></button>
            </form>

            <?php if ($ssoActive): ?>
                <!-- Multi-tenant: provider buttons for the resolved company are injected here. -->
                <div id="ssoPicker"></div>

                <?php if (!empty($ssoProviders)): ?>
                    <!-- Global providers serve every company, so show them up front
                         on any install (GH #156 - multi-tenant used to hide them). -->
                    <div class="sso-divider"><span></span><?php echo htmlspecialchars(t('self-service.login.or')); ?><span></span></div>
                    <?php foreach ($ssoProviders as $p): ?>
                        <a class="sso-provider-btn" href="../api/auth/oidc_login.php?provider=<?php echo (int)$p['id']; ?>&amp;portal=self-service"><?php echo htmlspecialchars($p['display_name']); ?></a>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (!$multiTenant): ?>
                    <?php if ($localAllowed): ?>
                        <a href="#" id="showLocalLink" class="ss-text-link"><?php echo htmlspecialchars(t('self-service.login.use_local_account')); ?></a>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>

            <div class="login-links">
                <?php /* ⚠️ NOT gated on $ssRegistrationEnabled (GH #134). This is the
                         only route to a password for somebody whose account was created
                         FOR them, and a desk that creates its customers by hand is
                         exactly the desk that leaves self-registration off — so gating
                         it would hide the link from the people who need it most. */ ?>
                <a href="forgot-password.php"><?php echo htmlspecialchars(t('self-service.login.forgot_password')); ?></a>
                <span class="divider">|</span>
                <?php if ($ssRegistrationEnabled): ?>
                <a href="register.php"><?php echo htmlspecialchars(t('self-service.login.create_account')); ?></a>
                <span class="divider">|</span>
                <?php endif; ?>
                <a href="../auth/login.php"><?php echo htmlspecialchars(t('self-service.login.analyst_login')); ?></a>
            </div>
        </div>

        <!-- MFA Challenge -->
        <div id="mfaSection" class="mfa-section">
            <div class="mfa-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#667eea" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
            </div>
            <div class="mfa-desc"><?php echo htmlspecialchars(t('self-service.login.mfa_desc')); ?></div>
            <form id="mfaForm" onsubmit="return handleMfa(event)" autocomplete="off">
                <div class="form-group">
                    <input type="text" id="otpCode" class="otp-input" maxlength="6" placeholder="000000" inputmode="numeric" autocomplete="one-time-code" required>
                </div>
                <button type="submit" class="login-button" id="mfaBtn"><?php echo htmlspecialchars(t('self-service.login.verify')); ?></button>
            </form>
            <div class="mfa-back">
                <a onclick="backToLogin()"><?php echo htmlspecialchars(t('self-service.login.back_to_login')); ?></a>
            </div>
        </div>
        <?php /* Outside both steps, so it shows on the password step and the code step alike. */ ?>
        <div class="powered-by"><a href="https://freeitsm.co.uk" target="_blank" rel="noopener"><?php echo htmlspecialchars(t('self-service.login.powered_by')); ?></a></div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>
    // The line under the heading as the page opened (Tagline 2, or the default).
    // The two-step code step borrows it for its own instruction and puts it back.
    const LOGIN_SUBTITLE = document.getElementById('loginSubtitle').textContent;

    async function handleLogin(e) {
        e.preventDefault();
        const btn = document.getElementById('loginBtn');
        const errEl = document.getElementById('errorMsg');
        errEl.style.display = 'none';
        btn.disabled = true;
        btn.textContent = t('self-service.login.signing_in');

        try {
            const resp = await fetch('../api/self-service/login.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    // May be an email OR a directory username — the endpoint
                    // looks the account up on both columns.
                    identifier: document.getElementById('email').value.trim(),
                    password: document.getElementById('password').value
                })
            });
            const data = await resp.json();
            if (data.success) {
                if (data.mfa_required) {
                    // Show MFA form
                    document.getElementById('loginSection').style.display = 'none';
                    document.getElementById('mfaSection').classList.add('active');
                    document.getElementById('loginSubtitle').textContent = t('self-service.login.subtitle_mfa');
                    setTimeout(() => document.getElementById('otpCode').focus(), 100);
                } else {
                    window.location.href = 'index.php';
                }
            } else {
                errEl.textContent = data.error;
                errEl.style.display = 'block';
                btn.disabled = false;
                btn.textContent = t('self-service.login.sign_in');
            }
        } catch (err) {
            errEl.textContent = t('self-service.login.login_failed');
            errEl.style.display = 'block';
            btn.disabled = false;
            btn.textContent = t('self-service.login.sign_in');
        }
    }

    async function handleMfa(e) {
        e.preventDefault();
        const btn = document.getElementById('mfaBtn');
        const errEl = document.getElementById('errorMsg');
        errEl.style.display = 'none';
        btn.disabled = true;
        btn.textContent = t('self-service.login.verifying');

        try {
            const resp = await fetch('../api/self-service/verify_login_otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    code: document.getElementById('otpCode').value.trim()
                })
            });
            const data = await resp.json();
            if (data.success) {
                window.location.href = 'index.php';
            } else {
                errEl.textContent = data.error;
                errEl.style.display = 'block';
                btn.disabled = false;
                btn.textContent = t('self-service.login.verify');
                document.getElementById('otpCode').value = '';
                document.getElementById('otpCode').focus();
            }
        } catch (err) {
            errEl.textContent = t('self-service.login.verify_failed');
            errEl.style.display = 'block';
            btn.disabled = false;
            btn.textContent = t('self-service.login.verify');
        }
    }

    function backToLogin() {
        document.getElementById('mfaSection').classList.remove('active');
        document.getElementById('loginSection').style.display = '';
        // Back to what the page opened with, which may be the admin's Tagline 2
        // rather than the built-in "Sign in to view your tickets".
        document.getElementById('loginSubtitle').textContent = LOGIN_SUBTITLE;
        document.getElementById('errorMsg').style.display = 'none';
        document.getElementById('loginBtn').disabled = false;
        document.getElementById('loginBtn').textContent = t('self-service.login.sign_in');
        document.getElementById('password').value = '';
        document.getElementById('otpCode').value = '';
    }
<?php if ($ssoActive): ?>
    // --- Email-first SSO router: type email -> routed to your provider, or fall
    // back to the local password form. Mirrors the analyst login page. ---
    (function () {
        var localAllowed  = <?php echo $localAllowed ? 'true' : 'false'; ?>;
        var emailEl       = document.getElementById('email');
        var pwGroup       = document.getElementById('passwordGroup');
        var continueBtn   = document.getElementById('continueBtn');
        var loginBtn      = document.getElementById('loginBtn');
        var showLocalLink = document.getElementById('showLocalLink');
        var picker        = document.getElementById('ssoPicker');
        var errEl         = document.getElementById('errorMsg');
        var revealed      = false;

        function clearPicker() { if (picker) picker.innerHTML = ''; }

        function revealLocal() {
            revealed = true;
            clearPicker();
            if (pwGroup) pwGroup.style.display = '';
            if (continueBtn) continueBtn.style.display = 'none';
            if (loginBtn) loginBtn.style.display = '';
            var pw = document.getElementById('password');
            if (pw) pw.focus();
        }

        // Company has 2+ IdPs and we can't tell which is yours → let you pick.
        function renderPicker(providers) {
            if (!picker) return;
            if (continueBtn) continueBtn.style.display = 'none';
            picker.innerHTML = '';
            var div = document.createElement('div');
            div.className = 'sso-divider';
            div.appendChild(document.createElement('span'));
            div.appendChild(document.createTextNode(t('self-service.login.choose_method')));
            div.appendChild(document.createElement('span'));
            picker.appendChild(div);
            providers.forEach(function (p) {
                var a = document.createElement('a');
                a.className = 'sso-provider-btn';
                a.href = '../api/auth/oidc_login.php?provider=' + encodeURIComponent(p.id) + '&portal=self-service';
                a.textContent = p.name;
                picker.appendChild(a);
            });
            if (localAllowed) {
                var l = document.createElement('a');
                l.href = '#';
                l.className = 'ss-text-link';
                l.textContent = t('self-service.login.use_local_account');
                l.addEventListener('click', function (e) { e.preventDefault(); revealLocal(); });
                picker.appendChild(l);
            }
        }

        async function resolve() {
            var email = (emailEl.value || '').trim();
            if (!email) {
                errEl.textContent = t('self-service.login.enter_email');
                errEl.style.display = 'block';
                return;
            }
            errEl.style.display = 'none';
            clearPicker();
            if (continueBtn) continueBtn.disabled = true;
            try {
                var r = await fetch('../api/auth/resolve_login.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ email: email, portal: 'self-service' })
                });
                var d = await r.json();
                if (d && d.mode === 'sso' && d.provider_id) {
                    window.location = '../api/auth/oidc_login.php?provider=' + d.provider_id + '&portal=self-service';
                    return;
                }
                if (d && d.mode === 'choose' && Array.isArray(d.providers) && d.providers.length) {
                    renderPicker(d.providers);
                    if (continueBtn) continueBtn.disabled = false;
                    return;
                }
            } catch (e) { /* fall through to local */ }
            if (localAllowed) {
                revealLocal();
            } else {
                errEl.textContent = t('self-service.login.no_sso_for_email');
                errEl.style.display = 'block';
            }
            if (continueBtn) continueBtn.disabled = false;
        }

        if (continueBtn) continueBtn.addEventListener('click', resolve);
        if (showLocalLink) showLocalLink.addEventListener('click', function (e) { e.preventDefault(); revealLocal(); });
        // Enter in the email field continues, rather than submitting an empty password.
        if (emailEl) emailEl.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !revealed) { e.preventDefault(); resolve(); }
        });
        <?php if ($forceLocal): ?>
        // Break-glass ?local=1 → straight to the local form.
        revealLocal();
        <?php endif; ?>
    })();
<?php endif; ?>
    </script>
<?php if ($brand && $brand['footer_text'] !== ''): ?>
    <div class="login-strip login-strip-footer"><?php echo htmlspecialchars($brand['footer_text']); ?></div>
<?php endif; ?>
<?php if ($brandPreview) { $previewDefaultHeading = t('self-service.login.heading'); require __DIR__ . '/../includes/branding_preview.php'; } ?>
</body>
</html>
