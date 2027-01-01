<?php
/**
 * Login page for Service Desk Ticketing System
 */
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ldap.php';
require_once __DIR__ . '/../includes/landing.php';   // re-issue the landing cookie on login (#63)
require_once __DIR__ . '/../includes/branding.php';   // logo + the login screen designer
require_once __DIR__ . '/../includes/rate_guard.php'; // the IP ban (5.12.0)
require_once __DIR__ . '/../includes/local_login_recovery.php'; // the recovery switch (GH #561)

/* The login screen's appearance. Read from the database, validated by
   includes/branding.php, and NEVER taken from the request:

     ?nobranding=1  renders the stock screen. 🔑 A safety valve, not a
                    bypass — it changes appearance only. Without it a
                    white-on-white design or an oversized logo locks
                    everybody out, INCLUDING the administrator who would
                    have to sign in to undo it.
     ?preview=1     lets an admin's settings screen drive this page live
                    over a same-origin BroadcastChannel. It applies COLOURS
                    AND LAYOUT ONLY, in that one browser, and never writes
                    anything. Cross-origin pages cannot post to a
                    BroadcastChannel, so nothing outside this install can
                    reach it. */
$brandNone    = isset($_GET['nobranding']);
$brandPreview = isset($_GET['preview']);
$brand        = $brandNone ? null : brandingLoginDesign();
$brandLogo    = $brandNone ? ((defined('BASE_URL') ? BASE_URL : '/') . BRANDING_DEFAULT_LOGO) : brandingLogoUrl();


/**
 * Translations, behind a guard.
 *
 * This page is the one screen where a fatal locks every analyst out of the
 * product, so i18n is loaded defensively rather than with a bare require: if
 * the locale files are missing or unreadable, tr() below falls back to the
 * English passed at the call site and the page still renders and still signs
 * people in. Nobody is logged in yet, so the language comes from the browser's
 * Accept-Language header rather than from a stored preference.
 */
$i18nReady = false;
try {
    if (is_file(__DIR__ . '/../includes/i18n.php')) {
        require_once __DIR__ . '/../includes/i18n.php';
        I18n::initFromSession();
        $i18nReady = class_exists('I18n');
        // Nobody is signed in here, so the language comes from Accept-Language.
        // That makes this page's body vary by a request header, and a proxy or
        // CDN in front of FreeITSM would otherwise be entitled to serve one
        // visitor's language to the next.
        if (!headers_sent()) header('Vary: Accept-Language');
    }
} catch (Throwable $e) {
    $i18nReady = false;   // English it is
}

// GH #443: how many days "Keep me signed in" lasts here; 0 = the tick is not offered.
$keepDays = 0;
try {
    $keepConn = connectToDatabase();
    if (keepSignedInReady($keepConn)) $keepDays = keepSignedInDays($keepConn);
} catch (Throwable $e) {
    $keepDays = 0;
}

/**
 * Translate, with the English as the last line of defence.
 *
 * Every call passes the English text it replaces, so a missing key, a broken
 * locale file or an i18n load failure all degrade to exactly what this page
 * showed before it was translated.
 */
function tr(string $key, string $english, array $params = []): string {
    global $i18nReady;
    if ($i18nReady) {
        try {
            $out = I18n::t('auth.' . $key, $params);
            // I18n::t() returns the key itself when it cannot resolve one.
            if ($out !== '' && $out !== 'auth.' . $key) return $out;
        } catch (Throwable $e) {
            // fall through to English
        }
    }
    foreach ($params as $k => $v) $english = str_replace('{' . $k . '}', (string)$v, $english);
    return $english;
}

// An SSO sign-in attempt that failed bounces back here with a message.
$sso_error = $_SESSION['sso_error'] ?? null;
unset($_SESSION['sso_error']);
if (isset($_GET['cancel_sso'])) {
    unset($_SESSION['sso_pending_portal'], $_SESSION['sso_portal_csrf']);
}

/**
 * Get a security setting from system_settings (returns string or null)
 */
function getSecuritySetting($conn, $key) {
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['setting_value'] : null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Must this analyst change their password before they can go anywhere?
 *
 * Two separate reasons, deliberately kept apart:
 *
 *  - must_change_password is a FLAG ON THE ACCOUNT. It is set on the seeded `admin`
 *    account, whose admin/freeitsm credentials were previously permanent — there was
 *    no column like this and nothing in the app forced, warned about or even nagged
 *    on the change, so the published default stayed valid on any install that never
 *    got round to it.
 *  - password expiry is a POLICY, off by default, driven by password_expiry_days.
 *
 * The column is read defensively: an install that has not run Database Verify since
 * this shipped has no must_change_password column, and login must keep working.
 */
function loginRequiresPasswordChange($conn, $analyst, $skipPasswordExpiry): bool {
    if (!empty($analyst['must_change_password'])) {
        return true;
    }
    return !$skipPasswordExpiry
        && isset($analyst['password_changed_datetime'])
        && isPasswordExpired($conn, $analyst['password_changed_datetime']);
}

/**
 * Check if password is expired based on system setting
 */
function isPasswordExpired($conn, $passwordChangedDatetime) {
    $days = (int)(getSecuritySetting($conn, 'password_expiry_days') ?? 0);
    if ($days <= 0) return false;
    if (empty($passwordChangedDatetime)) return true; // never changed
    $changed = new DateTime($passwordChangedDatetime, new DateTimeZone('UTC'));   // stored in UTC
    $now = new DateTime('now', new DateTimeZone('UTC'));
    return $now->diff($changed)->days >= $days;
}

/**
 * Log login attempt to system_logs
 */
function logLoginAttempt($conn, $analystId, $username, $success) {
    try {
        $details = json_encode([
            'username' => $username,
            'success' => $success,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown'
        ]);

        $sql = "INSERT INTO system_logs (log_type, analyst_id, details, created_datetime)
                VALUES ('login', ?, ?, UTC_TIMESTAMP())";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$analystId, $details]);
    } catch (Exception $e) {
        // Silently fail - don't break login if logging fails
        error_log('Failed to log login attempt: ' . $e->getMessage());
    }
}

// The page that sent the analyst here (includes/login_return.php). Kept in the session
// so it survives the POST, the MFA step and an SSO round trip. Opening the sign-in page
// plainly forgets an old one, so it cannot resurface on a later, ordinary sign-in.
// Not when an SSO attempt has just bounced back here with an error: that is the
// same sign-in, still under way.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (isset($_GET['return'])) {
        loginReturnRemember(is_string($_GET['return']) ? $_GET['return'] : null);
    } elseif (($_SERVER['QUERY_STRING'] ?? '') === '' && $sso_error === null
              && !isset($_SESSION['mfa_pending_analyst_id'])) {
        loginReturnRemember(null);
    }
}

// If already logged in, redirect to the page they came from, or the landing page
/* 🔴 …unless an administrator is PREVIEWING this page.

   Everybody who uses the login designer is, by definition, logged in — so
   without this exemption the preview iframe followed the redirect and showed
   the LANDING page while the panel above it said "Login screen". Ed spotted
   it immediately; the checks did not, because every one of them fetched this
   page WITHOUT a session. One run did return 302 and it was explained away as
   "the forged session is logged in" rather than followed up.

   ⚠️ Deliberately narrow: an ADMIN, and only with ?preview=1. Everyone else
   still gets the redirect, and this renders markup only — it grants nothing
   and changes no session state. */
$brandPreviewAllowed = $brandPreview && isset($_SESSION['analyst_id']) && !empty($_SESSION['is_admin']);
if (isset($_SESSION['analyst_id']) && !$brandPreviewAllowed) {
    header('Location: ' . loginReturnTake());
    exit;
}

// Handle MFA cancellation
if (isset($_GET['cancel_mfa'])) {
    unset($_SESSION['mfa_pending_analyst_id']);
    unset($_SESSION['mfa_pending_username']);
    unset($_SESSION['mfa_pending_name']);
    unset($_SESSION['mfa_pending_email']);
    unset($_SESSION['mfa_pending_allowed_modules']);
    unset($_SESSION['mfa_pending_keep']);
    // Starting the sign-in again keeps the page it was for.
    $cancelReturn = loginReturnPeek();
    header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'auth/login.php'
        . ($cancelReturn !== null ? '?return=' . rawurlencode($cancelReturn) : ''));
    exit;
}

$error = '';
$mfa_required = isset($_SESSION['mfa_pending_analyst_id']);
$ip_banned = false;

/**
 * Minutes this IP is still banned for, or 0. The ban is the 'login' scope of the
 * shared rate guard (includes/rate_guard.php) since 5.12.0 - it was this file's own
 * ip_login_bans table before, and it counts exactly as it did.
 */
function checkIpBan($conn, $ip) {
    return rateGuardBlockedMinutes($conn, 'login', (string)$ip);
}

/**
 * Record a suspicious IP attempt (non-existent user or locked account). Bans the IP
 * for 24 hours when it reaches the threshold: max_ip_attempts the first time, one
 * fewer after each ban, never below min_ip_attempts. Attempts never expire on their
 * own (window 0) - as before the move to the rate guard.
 */
function recordIpAttempt($conn, $ip) {
    $maxAttempts = (int)(getSecuritySetting($conn, 'max_ip_attempts') ?? 0);
    if ($maxAttempts <= 0) return;   // switched off
    $minAttempts = (int)(getSecuritySetting($conn, 'min_ip_attempts') ?? 2);
    rateGuardHit($conn, 'login', (string)$ip, $maxAttempts, 0, 24 * 60, true, $minAttempts);
}

// Handle login form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';
    // GH #443: "Keep me signed in" - only honoured while the setting is on.
    $keepRequested = !empty($_POST['keep_signed_in']) && $keepDays > 0;

    if (empty($username) || empty($password)) {
        $error = tr('err_missing', 'Please enter both username and password');
    } else {
        try {
            // Connect to database
            $dsn = "mysql:host=" . DB_SERVER . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $conn = new PDO($dsn, DB_USERNAME, DB_PASSWORD, dbConnectionOptions());   // UTC session — includes/db.php
            $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // Check IP ban
            $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $banMinutes = checkIpBan($conn, $clientIp);
            if ($banMinutes > 0) {
                http_response_code(429);
                $ip_banned = true;
                if ($banMinutes >= 60) {
                    $hours = floor($banMinutes / 60);
                    $error = $hours > 1
                        ? tr('err_throttled_hours_many', 'Too many failed attempts. Try again in {n} hours.', ['n' => $hours])
                        : tr('err_throttled_hours_one', 'Too many failed attempts. Try again in 1 hour.');
                } else {
                    $error = $banMinutes !== 1
                        ? tr('err_throttled_minutes_many', 'Too many failed attempts. Try again in {n} minutes.', ['n' => $banMinutes])
                        : tr('err_throttled_minutes_one', 'Too many failed attempts. Try again in 1 minute.');
                }
                logLoginAttempt($conn, null, $username, false);
                throw new Exception('__ip_banned__');
            }

            // Query for user (include MFA, lockout, trust, and password fields)
            // Falls back to basic query if security columns don't exist yet (pre db-verify)
            try {
                $sql = "SELECT id, username, password_hash, full_name, email, totp_enabled,
                               locked_until, failed_login_count, trust_device_enabled, password_changed_datetime,
                               auth_provider_id, must_change_password
                        FROM analysts WHERE username = ? AND is_active = 1";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$username]);
            } catch (Exception $colEx) {
                $sql = "SELECT id, username, password_hash, full_name, email, totp_enabled
                        FROM analysts WHERE username = ? AND is_active = 1";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$username]);
            }
            $analyst = $stmt->fetch(PDO::FETCH_ASSOC);

            // Check account lockout
            if ($analyst && !empty($analyst['locked_until'])) {
                // 🔴 Written in UTC (UTC_TIMESTAMP() below), so it must be READ as UTC.
                //   Read in PHP's own zone (Europe/London in the shipped config.php), the
                //   lock ended an hour early all summer - and the default lock is 30
                //   minutes, so it had expired the moment it was set: unlimited password
                //   guesses against any known username. Reported privately, October 2026.
                // TRAP: never new DateTime($dbValue) without a zone - the DB session is UTC.
                $lockedUntil = new DateTime($analyst['locked_until'], new DateTimeZone('UTC'));
                $now = new DateTime('now', new DateTimeZone('UTC'));
                if ($now < $lockedUntil) {
                    $remaining = $now->diff($lockedUntil);
                    $mins = $remaining->i + ($remaining->h * 60);
                    if ($mins < 1) $mins = 1;
                    $error = $mins !== 1
                        ? tr('err_locked_many', 'Account locked. Try again in {n} minutes.', ['n' => $mins])
                        : tr('err_locked_one', 'Account locked. Try again in 1 minute.');
                    logLoginAttempt($conn, $analyst['id'], $username, false);
                    recordIpAttempt($conn, $clientIp);
                } else {
                    // Lockout expired — reset
                    $resetStmt = $conn->prepare("UPDATE analysts SET failed_login_count = 0, locked_until = NULL WHERE id = ?");
                    $resetStmt->execute([$analyst['id']]);
                    $analyst['failed_login_count'] = 0;
                    $analyst['locked_until'] = null;
                }
            }

            // TRAP: take the attempt BEFORE the password is checked, in ONE statement. Counted
            // after a wrong answer (read the count, check, write count + 1), parallel wrong
            // passwords all read the same count and all got checked - far more guesses than
            // "Lock after" allows. The UPDATE only succeeds while attempts are left; the row
            // lock makes parallel requests queue, so exactly that many are ever checked.
            $attemptTaken = false;
            if (empty($error) && $analyst && array_key_exists('failed_login_count', $analyst)) {
                $maxFailed = (int)(getSecuritySetting($conn, 'max_failed_logins') ?? 0);
                if ($maxFailed > 0) {
                    $take = $conn->prepare("UPDATE analysts SET failed_login_count = COALESCE(failed_login_count, 0) + 1
                                             WHERE id = ? AND COALESCE(failed_login_count, 0) < ? AND (locked_until IS NULL OR locked_until <= UTC_TIMESTAMP())");
                    $take->execute([(int)$analyst['id'], $maxFailed]);
                    if ($take->rowCount() === 0) {
                        // None left: lock now if a burst used them up before any failure could.
                        $lockoutMins = max(1, (int)(getSecuritySetting($conn, 'lockout_duration_minutes') ?? 30));
                        $conn->prepare("UPDATE analysts SET locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE) WHERE id = ? AND (locked_until IS NULL OR locked_until <= UTC_TIMESTAMP())")
                             ->execute([$lockoutMins, (int)$analyst['id']]);
                        $error = tr('err_locked_many', 'Account locked. Try again in {n} minutes.', ['n' => $lockoutMins]);
                        logLoginAttempt($conn, $analyst['id'], $username, false);
                        recordIpAttempt($conn, $clientIp);
                    } else {
                        $attemptTaken = true;
                    }
                }
            }

            // --- Decide HOW to check this password ------------------------
            // Three cases:
            //   a) the analyst is assigned to a directory (LDAP) provider   -> bind
            //   b) the analyst is local                                     -> password_verify
            //   c) no analyst row at all                                    -> the user may be a
            //      brand-new employee who only exists in the directory; ask each
            //      LDAP provider and just-in-time create them. This is the whole
            //      point of the feature (GitHub #47): nobody wants to hand-create
            //      an account for every new starter.
            // An analyst assigned to an OIDC provider is NOT allowed through this
            // form at all — they must use the SSO button.
            $authOk           = false;
            $ldapProviderUsed = null;
            $ldapCandidates   = [];

            if (empty($error)) {
                $assignedProviderId = (int)($analyst['auth_provider_id'] ?? 0);

                // GH #561: with the server-side recovery switch on, an ACTIVE
                // ADMINISTRATOR moved onto single sign-on may use their FreeITSM
                // password again - the way back in when the provider refuses
                // everyone. Lockout and the IP ban above still apply.
                $recoveryAdmin = false;
                if ($analyst && $assignedProviderId > 0 && localLoginForced()) {
                    $adm = $conn->prepare('SELECT is_admin FROM analysts WHERE id = ?');
                    $adm->execute([(int)$analyst['id']]);
                    $recoveryAdmin = (int)$adm->fetchColumn() === 1;
                }

                if ($analyst && $assignedProviderId > 0 && !$recoveryAdmin) {
                    // ldapGetProvider() returns null for a non-LDAP provider, which
                    // is how an OIDC-assigned analyst is kept off this form.
                    $assigned = ldapGetProvider($conn, $assignedProviderId);
                    if ($assigned && (int)$assigned['enabled'] === 1) {
                        $ldapCandidates = [$assigned];
                    } else {
                        $error = tr('err_sso_account', 'This account signs in with single sign-on. Please use the sign-in button above.');
                    }

                } elseif ($analyst) {
                    $authOk = password_verify($password, $analyst['password_hash']);
                    // "Allow local login" off (System -> Single Sign-On) means SSO-only: a FreeITSM
                    // password signs in only an administrator - the break-glass the help promises
                    // (?local=1 shows them the form). Directory (LDAP) passwords are not local and
                    // are unaffected. Checked after the password, so it tells a guesser nothing.
                    // TRAP: hiding the form is not enough - this POST is reachable without it.
                    if ($authOk && getSecuritySetting($conn, 'local_login_enabled') === '0') {
                        $adm = $conn->prepare('SELECT is_admin FROM analysts WHERE id = ?');
                        $adm->execute([(int)$analyst['id']]);
                        if ((int)$adm->fetchColumn() !== 1) {
                            $authOk = false;
                            $error = tr('err_local_off', 'Signing in with a FreeITSM password is switched off here. Please use single sign-on.');
                            logLoginAttempt($conn, (int)$analyst['id'], $username, false);
                        }
                    }

                } else {
                    $ldapCandidates = ldapAnalystProviders($conn);
                }
            }

            // Both directory cases run the same resolve/link/JIT path, so the
            // first login and every later one behave identically.
            foreach ($ldapCandidates as $ldapProvider) {
                $res = ldapAuthenticate($ldapProvider, $username, $password);
                if (!$res['ok']) {
                    continue; // wrong password, or this directory doesn't know them
                }

                // The password is right — but that alone must not grant analyst
                // access, or every employee in the directory becomes an analyst
                // (GitHub #47). The configured groups decide.
                $role = ldapAccessRole($ldapProvider, $res['user']);
                if ($role !== 'analyst') {
                    $error = ($role === 'user')
                        // Correct credentials, wrong portal: point them somewhere useful.
                        ? tr('err_not_analyst', 'Your account does not have analyst access. Please use the self-service portal.')
                        : tr('err_no_group', 'Your account is not a member of a group that grants access to FreeITSM.');
                    logLoginAttempt($conn, null, $username, false);
                    break;
                }

                $resolved = ldapResolveAnalyst($conn, $ldapProvider, $res['user']);
                if (!$resolved['ok']) {
                    $error = $resolved['error'];
                    break;
                }
                $reload = $conn->prepare(
                    "SELECT id, username, password_hash, full_name, email, totp_enabled,
                            locked_until, failed_login_count, trust_device_enabled,
                            password_changed_datetime, auth_provider_id, must_change_password
                       FROM analysts WHERE id = ? AND is_active = 1"
                );
                $reload->execute([$resolved['analyst_id']]);
                $analyst = $reload->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($analyst) {
                    $authOk           = true;
                    $ldapProviderUsed = $ldapProvider;
                }
                break; // the directory answered; do not try the others
            }

            // A directory-backed analyst has no usable local password, so local
            // password expiry must never apply to them — force_password_change.php
            // would ask them to change a password that does not exist.
            $skipPasswordExpiry = ($ldapProviderUsed !== null);

            if (empty($error) && $analyst && $authOk) {
                // Reset failed login counter on success (the attempt taken above counts too)
                if (!empty($analyst['failed_login_count']) || $attemptTaken) {
                    try {
                        $resetStmt = $conn->prepare("UPDATE analysts SET failed_login_count = 0, locked_until = NULL WHERE id = ?");
                        $resetStmt->execute([$analyst['id']]);
                    } catch (Exception $e) { /* columns may not exist yet */ }
                }

                // Check if MFA is enabled
                if (!empty($analyst['totp_enabled'])) {
                    // Check for trusted device cookie — skip MFA if valid
                    $trustedDeviceValid = false;
                    $tdCookie = (string)($_COOKIE['trusted_device'] ?? '');
                    if ($tdCookie !== '' && ctype_xdigit($tdCookie) && strlen($tdCookie) % 2 === 0
                        && !empty($analyst['trust_device_enabled'])) {
                        // TRAP: the trust duration is read HERE, at sign-in, not only when
                        // the device was trusted. expires_datetime is fixed when the row is
                        // written, so on its own it ignores a later change to the setting:
                        // 0 ("disable entirely") left every trusted device skipping OTP, and
                        // 30 -> 1 day left them trusted for the old 30 (#429). The device must
                        // pass BOTH its own expiry and today's duration.
                        $tdDaysStmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'trusted_device_days'");
                        $tdDaysStmt->execute();
                        $trustDays = (int)($tdDaysStmt->fetchColumn() ?: 0);
                        if ($trustDays > 0) {
                            $tokenHash = hash('sha256', hex2bin($tdCookie));
                            $tdStmt = $conn->prepare("SELECT id FROM trusted_devices
                                                      WHERE device_token_hash = ? AND analyst_id = ?
                                                        AND expires_datetime > UTC_TIMESTAMP()
                                                        AND created_datetime > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)");
                            $tdStmt->execute([$tokenHash, $analyst['id'], $trustDays]);
                            if ($tdStmt->fetch()) {
                                $trustedDeviceValid = true;
                            }
                        }
                    }

                    if ($trustedDeviceValid) {
                        // Trusted device — skip MFA, complete login directly
                        // New identity, new session id: never carry on using the id the
                        // browser arrived with, or anyone who could set it beforehand
                        // shares the logged-in session. See includes/session_security.php.
                        sessionPromoteToAuthenticated();
                        $_SESSION['analyst_id'] = $analyst['id'];
                        $_SESSION['analyst_username'] = $analyst['username'];
                        $_SESSION['analyst_name'] = $analyst['full_name'];
                        $_SESSION['analyst_email'] = $analyst['email'];

                        // Landing preference follows the person, not the browser (#63).
                        landingRefreshCookieFromPreference($conn, (int)$analyst['id']);

                        $updateSql = "UPDATE analysts SET last_login_datetime = UTC_TIMESTAMP() WHERE id = ?";
                        $updateStmt = $conn->prepare($updateSql);
                        $updateStmt->execute([$analyst['id']]);

                        $_SESSION['allowed_modules'] = getAnalystAllowedModules($conn, $analyst['id']);
                        logLoginAttempt($conn, $analyst['id'], $username, true);
                        if ($keepRequested) keepSignedInIssue($conn, (int)$analyst['id']);   // GH #443

                        // Must this password change before anything else?
                        if (loginRequiresPasswordChange($conn, $analyst, $skipPasswordExpiry)) {
                            $_SESSION['password_expired'] = true;
                            header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'auth/force_password_change.php');
                        } else {
                            header('Location: ' . loginReturnTake());
                        }
                        exit;
                    }

                    // MFA required - store pending state, don't complete login yet
                    $_SESSION['mfa_pending_analyst_id'] = $analyst['id'];
                    $_SESSION['mfa_pending_username'] = $analyst['username'];
                    $_SESSION['mfa_pending_name'] = $analyst['full_name'];
                    $_SESSION['mfa_pending_email'] = $analyst['email'];
                    $_SESSION['mfa_pending_allowed_modules'] = getAnalystAllowedModules($conn, $analyst['id']);
                    // GH #443: the token is made only once the code is right too (verify_login_otp.php).
                    $_SESSION['mfa_pending_keep'] = $keepRequested;

                    // Log successful password step
                    logLoginAttempt($conn, $analyst['id'], $username, true);

                    // Flag so the HTML below renders the MFA form on this same request
                    $mfa_required = true;
                } else {
                    // No MFA - complete login directly
                    sessionPromoteToAuthenticated();   // rotate the session id — see above
                    $_SESSION['analyst_id'] = $analyst['id'];
                    $_SESSION['analyst_username'] = $analyst['username'];
                    $_SESSION['analyst_name'] = $analyst['full_name'];
                    $_SESSION['analyst_email'] = $analyst['email'];

                    // Landing preference follows the person, not the browser (#63).
                    landingRefreshCookieFromPreference($conn, (int)$analyst['id']);

                    // Update last login time
                    $updateSql = "UPDATE analysts SET last_login_datetime = UTC_TIMESTAMP() WHERE id = ?";
                    $updateStmt = $conn->prepare($updateSql);
                    $updateStmt->execute([$analyst['id']]);

                    // Load module permissions
                    $_SESSION['allowed_modules'] = getAnalystAllowedModules($conn, $analyst['id']);

                    // Log successful login
                    logLoginAttempt($conn, $analyst['id'], $username, true);
                    if ($keepRequested) keepSignedInIssue($conn, (int)$analyst['id']);   // GH #443

                    // Must this password change before anything else?
                    if (loginRequiresPasswordChange($conn, $analyst, $skipPasswordExpiry)) {
                        $_SESSION['password_expired'] = true;
                        header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'auth/force_password_change.php');
                    } else {
                        header('Location: ' . loginReturnTake());
                    }
                    exit;
                }
            } else if (empty($error)) {
                // Failed login — track attempts and possibly lock
                if ($analyst && $attemptTaken) {
                    // Already counted when it was taken; lock once that was the last one.
                    $maxFailed = (int)(getSecuritySetting($conn, 'max_failed_logins') ?? 0);
                    $lockoutMins = (int)(getSecuritySetting($conn, 'lockout_duration_minutes') ?? 30);
                    $now = $conn->prepare("SELECT failed_login_count FROM analysts WHERE id = ?");
                    $now->execute([(int)$analyst['id']]);
                    if ((int)$now->fetchColumn() >= $maxFailed) {
                        $conn->prepare("UPDATE analysts SET locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE) WHERE id = ?")
                             ->execute([(int)$lockoutMins, (int)$analyst['id']]);
                    }
                } elseif ($analyst && array_key_exists('failed_login_count', $analyst)) {
                    $newCount = ($analyst['failed_login_count'] ?? 0) + 1;
                    $maxFailed = (int)(getSecuritySetting($conn, 'max_failed_logins') ?? 0);
                    $lockoutMins = (int)(getSecuritySetting($conn, 'lockout_duration_minutes') ?? 30);

                    if ($maxFailed > 0 && $newCount >= $maxFailed) {
                        $lockStmt = $conn->prepare("UPDATE analysts SET failed_login_count = ?, locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE) WHERE id = ?");
                        $lockStmt->execute([(int)$newCount, (int)$lockoutMins, (int)$analyst['id']]);
                    } else {
                        $incStmt = $conn->prepare("UPDATE analysts SET failed_login_count = ? WHERE id = ?");
                        $incStmt->execute([(int)$newCount, (int)$analyst['id']]);
                    }
                }

                logLoginAttempt($conn, $analyst ? $analyst['id'] : null, $username, false);
                $error = tr('err_invalid', 'Invalid username or password');

                // Track IP for non-existent accounts (brute force enumeration)
                if (!$analyst) {
                    recordIpAttempt($conn, $clientIp);
                }
            }

        } catch (Exception $e) {
            if ($e->getMessage() !== '__ip_banned__') {
                require_once __DIR__ . '/../includes/db_errors.php';
                $error = tr('err_exception', 'Login error: {message}', ['message' => dbSafeClientMessage($e, 'a server error. The details are in the server log.')]);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(class_exists('I18n') ? I18n::getLocale() : 'en'); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle(null, tr('sign_in', 'Sign In'))); ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            /* The default IS the old hardcoded gradient, so an install that has
               never opened the designer looks exactly as it always did. */
            background: var(--login-bg, linear-gradient(135deg, #667eea 0%, #764ba2 100%));
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            position: relative;
        }

        /* A background photograph is dimmed behind the form rather than the
           form being made opaque — the picture still reads, the words still
           contrast. 0% dim leaves it untouched. */
        body::before {
            content: '';
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, var(--login-dim, 0));
            pointer-events: none;
        }

        /* Where the form sits. `margin` rather than `align-items`, so the
           banner and footer strips stay full width. */
        body[data-form-pos="left"]  .login-container { margin-right: auto; margin-left: 6vw; }
        body[data-form-pos="right"] .login-container { margin-left: auto; margin-right: 6vw; }

        /* Card treatments. `glass` needs a fallback colour: backdrop-filter is
           unsupported in enough places that a transparent card would otherwise
           render as unreadable text on a photograph. */
        body[data-card="glass"] .login-container {
            background: rgba(255, 255, 255, 0.82);
            backdrop-filter: blur(14px);
            border: 1px solid rgba(255, 255, 255, 0.5);
        }
        body[data-card="flat"] .login-container {
            box-shadow: none;
            border: 1px solid rgba(0, 0, 0, 0.12);
        }

        /* The strips. Fixed so they frame the screen rather than scrolling
           with a tall form on a phone. */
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

        /* Pulled up into the header's 30px bottom margin, so the lines sit
           under the heading rather than halfway to the form. */
        .login-taglines { margin: -14px 0 22px; }
        .login-taglines:not(:has(.login-tagline:not([hidden]))) { display: none; }
        .login-tagline {
            margin: 0 0 var(--space-1, 4px);
            color: #555;
            font-size: var(--font-size-lg, 14px);
            text-align: center;
        }
        body[data-logo-pos="hidden"] .login-header img { display: none; }
        body[data-logo-pos="top-left"]   .login-header,
        body[data-logo-pos="top-centre"] .login-header { text-align: center; }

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
            /* Both settings are MAXIMA and the logo fits inside them, keeping its
               own proportions — a square logo held to 250px wide would otherwise
               be 250px tall and swallow the card. `min(…, 100%)` keeps the phone
               guarantee: the card is 400px but only ~296px of it is usable at
               360px wide, and this logo is REPLACEABLE, so a customer's 600px
               file must not push the card wider than the screen. */
            width: auto;
            height: auto;
            max-width: min(var(--login-logo-size, 250px), 100%);
            max-height: var(--login-logo-height, none);
            margin-bottom: 25px;
        }

        .login-header h1 {
            color: #333;
            font-size: 28px;
            margin-bottom: 10px;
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
            font-size: var(--font-size-lg, 14px);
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
        }

        /* GH #443 */
        .keep-signed-in { display: flex; align-items: center; gap: var(--space-2, 8px); margin: -4px 0 var(--space-4, 16px); font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); cursor: pointer; }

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

        .login-button:hover {
            transform: translateY(-2px);
        }

        .login-button:active {
            transform: translateY(0);
        }

        .forgot-link {
            display: block;
            text-align: center;
            margin-top: var(--space-4, 16px);
            color: #999;
            text-decoration: none;
            font-size: var(--font-size-md, 13px);
        }

        .forgot-link:hover { color: #666; }

        /* The way across to the self-service portal (#82). Sits below the form and
           any Forgot password link, separated by a rule so it reads as "you are on
           the wrong page" rather than as another sign-in option. */
        .portal-link {
            margin-top: 22px;
            padding-top: var(--space-4, 16px);
            border-top: 1px solid #eee;
            text-align: center;
            font-size: var(--font-size-md, 13px);
        }
        .portal-link a {
            color: #667eea;
            text-decoration: none;
        }
        .portal-link a:hover { text-decoration: underline; }
        /* "Powered by FreeITSM" - very faint and small, the last line inside the
           card (Ed). currentColor + opacity, so it suits a dark card too. */
        .powered-by { margin-top: 14px; text-align: center; font-size: var(--font-size-xs, 11px); letter-spacing: .3px; opacity: .38; }
        .powered-by a { color: inherit; text-decoration: none; }
        .powered-by a:hover { text-decoration: underline; }

        /* MFA challenge styles */
        .mfa-icon {
            text-align: center;
            margin-bottom: var(--space-5, 20px);
        }

        .mfa-icon svg {
            width: 48px;
            height: 48px;
            color: #667eea;
        }

        .mfa-subtitle {
            text-align: center;
            color: #666;
            font-size: var(--font-size-lg, 14px);
            margin-bottom: var(--space-6, 24px);
            line-height: 1.5;
        }

        .otp-input-field {
            width: 100%;
            padding: 14px;
            border: 2px solid #ddd;
            border-radius: 5px;
            font-size: var(--font-size-4xl, 24px);
            text-align: center;
            letter-spacing: 8px;
            font-family: 'Consolas', 'Courier New', monospace;
            transition: border-color 0.3s;
        }

        .otp-input-field:focus {
            outline: none;
            border-color: #667eea;
        }

        .mfa-cancel {
            display: block;
            text-align: center;
            margin-top: var(--space-4, 16px);
            color: #999;
            text-decoration: none;
            font-size: var(--font-size-md, 13px);
        }

        .mfa-cancel:hover { color: #666; }

        .mfa-error {
            background: #fee;
            color: #c33;
            padding: 10px 14px;
            border-radius: 5px;
            margin-bottom: var(--space-4, 16px);
            font-size: var(--font-size-md, 13px);
            border-left: 4px solid #c33;
            display: none;
        }

        /* Local-account sign-in modal (shown when SSO is leading) */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            display: none;
            justify-content: center;
            align-items: center;
            padding: var(--space-5, 20px);
            z-index: 1000;
        }

        .modal-overlay.open { display: flex; }

        .modal-box {
            background: #fff;
            padding: var(--space-8, 32px);
            border-radius: var(--radius-xl, 10px);
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.3);
            width: 100%;
            max-width: 360px;
            position: relative;
        }

        .modal-box h2 {
            color: #333;
            font-size: var(--font-size-3xl, 20px);
            text-align: center;
            margin-bottom: var(--space-6, 24px);
        }

        .modal-close {
            position: absolute;
            top: 12px;
            right: 16px;
            background: none;
            border: none;
            font-size: var(--font-size-4xl, 24px);
            line-height: 1;
            color: #999;
            cursor: pointer;
        }

        .modal-close:hover { color: #333; }
    </style>
</head>
<body<?php if ($brand): ?> data-form-pos="<?php echo htmlspecialchars($brand['form_position']); ?>" data-card="<?php echo htmlspecialchars($brand['card_style']); ?>" data-logo-pos="<?php echo htmlspecialchars($brand['logo_position']); ?>" style="<?php echo htmlspecialchars(brandingLoginCss($brand)); ?>"<?php endif; ?>>
<?php if ($brand && $brand['banner_position'] !== 'off' && $brand['banner_text'] !== ''): ?>
    <div class="login-strip login-strip-banner" data-at="<?php echo htmlspecialchars($brand['banner_position']); ?>"><?php echo htmlspecialchars($brand['banner_text']); ?></div>
<?php endif; ?>
    <div class="login-container">
        <div class="login-header">
            <!-- The organisation's logo, not a hardcoded file (GH #87). -->
            <img src="<?php echo htmlspecialchars($brandLogo); ?>" alt="Company Logo">
            <?php if ($mfa_required): ?>
                <h1><?php echo htmlspecialchars(tr('mfa_heading', 'Verification')); ?></h1>
            <?php else: ?>
                <h1><?php echo htmlspecialchars($brand && $brand['heading'] !== '' ? $brand['heading'] : tr('heading', 'ITSM Login')); ?></h1>
            <?php endif; ?>
        </div>
        <?php /* Both lines are always printed, empty ones hidden, so the branding
                 preview fills in the SAME elements the page uses rather than
                 guessing where to put new ones (GH #150). */ ?>
        <?php if (!$mfa_required): ?>
            <div class="login-taglines">
                <?php foreach (['1' => 'subheading', '2' => 'subheading2'] as $n => $f): $v = $brand[$f] ?? ''; ?>
                    <p class="login-tagline" data-tagline="<?php echo $n; ?>"<?php echo $v === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($v); ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($mfa_required): ?>
            <!-- MFA Challenge Form -->
            <div class="mfa-icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                </svg>
            </div>
            <p class="mfa-subtitle"><?php echo htmlspecialchars(tr('mfa_prompt', 'Enter the 6-digit code from your authenticator app')); ?></p>
            <div id="mfaError" class="mfa-error"></div>
            <div class="form-group">
                <input type="text" id="otpCode" class="otp-input-field" maxlength="6" inputmode="numeric" autocomplete="one-time-code" autofocus placeholder="------">
            </div>
            <button type="button" class="login-button" id="verifyBtn" onclick="verifyOtp()"><?php echo htmlspecialchars(tr('mfa_verify', 'Verify')); ?></button>
            <a href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>auth/login.php?cancel_mfa=1" class="mfa-cancel"><?php echo htmlspecialchars(tr('mfa_cancel', 'Cancel and return to login')); ?></a>

            <script>
            // Auto-submit when 6 digits entered
            document.getElementById('otpCode').addEventListener('input', function() {
                this.value = this.value.replace(/[^0-9]/g, '');
                if (this.value.length === 6) {
                    verifyOtp();
                }
            });

            // Enter key submits
            document.getElementById('otpCode').addEventListener('keydown', function(e) {
                if (e.key === 'Enter') verifyOtp();
            });

            async function verifyOtp() {
                const code = document.getElementById('otpCode').value.trim();
                if (code.length !== 6) return;

                const btn = document.getElementById('verifyBtn');
                const errEl = document.getElementById('mfaError');
                btn.disabled = true;
                btn.textContent = <?php echo json_encode(tr('mfa_verifying', 'Verifying...')); ?>;
                errEl.style.display = 'none';

                try {
                    const resp = await fetch('<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>api/myaccount/verify_login_otp.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ code: code })
                    });
                    const data = await resp.json();
                    if (data.success) {
                        window.location.href = data.redirect || '<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>index.php';
                    } else {
                        errEl.textContent = data.error;
                        errEl.style.display = 'block';
                        document.getElementById('otpCode').value = '';
                        document.getElementById('otpCode').focus();
                        btn.disabled = false;
                        btn.textContent = <?php echo json_encode(tr('mfa_verify', 'Verify')); ?>;
                    }
                } catch (e) {
                    errEl.textContent = <?php echo json_encode(tr('mfa_failed', 'Verification failed. Please try again.')); ?>;
                    errEl.style.display = 'block';
                    btn.disabled = false;
                    btn.textContent = <?php echo json_encode(tr('mfa_verify', 'Verify')); ?>;
                }
            }
            </script>
        <?php else: ?>
            <!-- Standard Login Form -->
            <?php if (!empty($sso_error)): ?>
                <div class="error-message"><?php echo htmlspecialchars($sso_error); ?></div>
            <?php endif; ?>

            <?php
            // Work out SSO / local availability to lay out the login page.
            $ssoProviders = [];
            $ssoOn = false; $localOn = true;
            try {
                $ssoConn = connectToDatabase();
                $cfg = [];
                foreach ($ssoConn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('sso_enabled','local_login_enabled')") as $r) {
                    $cfg[$r['setting_key']] = $r['setting_value'];
                }
                $ssoOn   = ($cfg['sso_enabled'] ?? '0') === '1';
                $localOn = ($cfg['local_login_enabled'] ?? '1') !== '0';
                if ($ssoOn) {
                    // Only GLOBAL providers (tenant_id IS NULL) belong on the analyst
                    // login — tenant-scoped providers are client companies' own IdPs
                    // for the self-service portal, not for MSP staff.
                    // protocol='oidc' ONLY: an LDAP provider has no button and nothing
                    // to redirect to — its users type their directory password into the
                    // ordinary form below, and login.php checks it by bind.
                    //
                    // 5.11.0: a provider can keep its button off this page
                    // (analyst_show_button = 0) - say a new one a few analysts are
                    // trying. The analysts assigned to it still get there through
                    // the email box (api/auth/resolve_login.php routes by that).
                    require_once __DIR__ . '/../includes/sso_identity.php';
                    $btnCol = ssoAnalystButtonColumnReady($ssoConn) ? 'analyst_show_button' : '1';
                    $ssoAll = $ssoConn->query("SELECT id, display_name, $btnCol AS show_button FROM auth_providers WHERE enabled = 1 AND tenant_id IS NULL AND protocol = 'oidc' ORDER BY sort_order, display_name")->fetchAll(PDO::FETCH_ASSOC);
                    $ssoProviders = array_values(array_filter($ssoAll, fn($p) => (int)$p['show_button'] === 1));
                    // TRAP: with every button hidden the email box must STILL show -
                    // it is how the assigned analysts reach their provider. Hiding a
                    // button must never switch the router off (as on the portal, GH #147).
                    $ssoRouterNeeded = !empty($ssoAll);
                }
                // Is a directory configured? Directory users sign in through the
                // username/password form, so calling it "a local account" would be a
                // lie to exactly the people who need to click it — they have no local
                // account at all.
                $hasLdap = (int)$ssoConn->query("SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND tenant_id IS NULL AND protocol = 'ldap'")->fetchColumn() > 0;
            } catch (Exception $e) { $ssoProviders = []; $hasLdap = false; }
            $ssoActive = $ssoOn && !empty($ssoRouterNeeded);
            $localLinkLabel = !empty($hasLdap)
                ? tr('reveal_local_ldap', 'Sign in with a username and password')
                : tr('reveal_local_plain', 'Sign in with a local account');
            // Break-glass: ?local=1 always reveals the local form, even when local login is "off",
            // and so does the server-side recovery switch (GH #561, includes/local_login_recovery.php).
            $forceLocal = isset($_GET['local']) || localLoginForced();
            // Is local login permitted at all (for the reveal link / email-first fallback)?
            $localAllowed = $localOn || $forceLocal;
            $divider = 'display:flex;align-items:center;gap:10px;margin:var(--space-5, 20px) 0 14px;color:#9aa;font-size:var(--font-size-sm, 12px);';
            ?>

            <?php if ($ssoActive): ?>
                <!-- Email-first router: type email -> routed to your provider (or fall back to local) -->
                <div id="emailFirst">
                    <div class="form-group">
                        <label for="ssoEmail"><?php echo htmlspecialchars(tr('email', 'Email')); ?></label>
                        <?php /* TRAP: no autofocus in the Branding preview - a focused field in the
                                 iframe scrolls System -> Branding down past its own heading. */ ?>
                        <input type="email" id="ssoEmail" <?php echo $brandPreview ? '' : 'autofocus'; ?> autocomplete="username" placeholder="<?php echo htmlspecialchars(tr('email_placeholder', 'you@example.com')); ?>">
                    </div>
                    <button type="button" class="login-button" id="continueBtn"><?php echo htmlspecialchars(tr('continue', 'Continue')); ?></button>
                    <div class="error-message" id="routerError" style="display:none;margin-top:10px;"></div>
                </div>
                <?php if ($ssoProviders): ?>
                <div style="<?php echo $divider; ?>"><span style="flex:1;height:1px;background:#ddd;"></span><?php echo htmlspecialchars(tr('or', 'or')); ?><span style="flex:1;height:1px;background:#ddd;"></span></div>
                <?php endif; ?>
                <?php foreach ($ssoProviders as $p): ?>
                    <a href="<?php echo htmlspecialchars(BASE_URL . 'api/auth/oidc_login.php?provider=' . (int)$p['id']); ?>"
                       style="display:block;text-align:center;padding:11px;margin-bottom:var(--space-2, 8px);border:1px solid #cfd8dc;border-radius:var(--radius-md, 6px);color:#37474f;text-decoration:none;font-weight:600;font-size:var(--font-size-lg, 14px);background:#fff;">
                        <?php echo htmlspecialchars($p['display_name']); ?>
                    </a>
                <?php endforeach; ?>

                <?php if ($localAllowed): ?>
                    <a href="#" id="showLocalLink" class="forgot-link" style="display:block;margin-top:14px;"><?php echo htmlspecialchars($localLinkLabel); ?></a>
                <?php endif; ?>

                <!-- Username + password sign-in lives in its own modal when SSO is
                     leading. It serves BOTH local accounts and directory (LDAP)
                     users, so its wording must not claim to be local-only. -->
                <div class="modal-overlay" id="localModal">
                    <div class="modal-box">
                        <button type="button" class="modal-close" id="localModalClose" aria-label="Close">&times;</button>
                        <h2><?php echo !empty($hasLdap) ? 'Sign in' : 'Local account'; ?></h2>
                        <?php if ($error): ?>
                            <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
                        <?php endif; ?>
                        <form method="POST" action="" autocomplete="off" id="localLoginForm">
                            <div class="form-group">
                                <label for="username"><?php echo htmlspecialchars(!empty($hasLdap) ? tr('username_or_email', 'Username or email') : tr('username', 'Username')); ?></label>
                                <input type="text" id="username" name="username" required autocomplete="off">
                            </div>
                            <div class="form-group">
                                <label for="password"><?php echo htmlspecialchars(tr('password', 'Password')); ?></label>
                                <input type="password" id="password" name="password" required autocomplete="off">
                            </div>
                            <?php if ($keepDays > 0): /* GH #443 */ ?>
                            <label class="keep-signed-in"><input type="checkbox" name="keep_signed_in" value="1"> <?php echo htmlspecialchars(($keepDays === 1 ? tr('keep_signed_in_one', 'Keep me signed in for 1 day') : tr('keep_signed_in', 'Keep me signed in for {days} days', ['days' => $keepDays]))); ?></label>
                            <?php endif; ?>
                            <button type="submit" class="login-button"><?php echo htmlspecialchars(tr('sign_in', 'Sign In')); ?></button>
                        </form>
                        <a href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>auth/forgot-password.php" class="forgot-link"><?php echo htmlspecialchars(tr('forgot', 'Forgot password?')); ?></a>
                    </div>
                </div>

                <script>
                (function () {
                    var BASE = <?php echo json_encode(BASE_URL); ?>;
                    var localAllowed = <?php echo $localAllowed ? 'true' : 'false'; ?>;
                    var contBtn = document.getElementById('continueBtn');
                    var emailEl = document.getElementById('ssoEmail');
                    var routerErr = document.getElementById('routerError');
                    var modal = document.getElementById('localModal');
                    var showLocalLink = document.getElementById('showLocalLink');
                    var modalClose = document.getElementById('localModalClose');

                    function openModal(focus) {
                        if (modal) modal.classList.add('open');
                        if (focus) { var u = document.getElementById('username'); if (u) u.focus(); }
                    }
                    function closeModal() { if (modal) modal.classList.remove('open'); }

                    if (showLocalLink) showLocalLink.addEventListener('click', function (e) { e.preventDefault(); openModal(true); });
                    if (modalClose) modalClose.addEventListener('click', closeModal);
                    if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
                    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });

                    <?php if ($error || $forceLocal): ?>
                    // A failed local login (or break-glass ?local=1) — open straight to the local form.
                    openModal(true);
                    <?php endif; ?>

                    async function resolve() {
                        var email = (emailEl.value || '').trim();
                        if (!email) { routerErr.textContent = <?php echo json_encode(tr('js_need_email', 'Please enter your email.')); ?>; routerErr.style.display = 'block'; return; }
                        routerErr.style.display = 'none';
                        contBtn.disabled = true;
                        try {
                            var r = await fetch(BASE + 'api/auth/resolve_login.php', {
                                method: 'POST', headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ email: email })
                            });
                            var d = await r.json();
                            if (d && d.mode === 'sso' && d.provider_id) {
                                window.location = BASE + 'api/auth/oidc_login.php?provider=' + d.provider_id;
                                return;
                            }
                        } catch (e) { /* fall through to local */ }
                        // local or unknown email
                        if (localAllowed) {
                            openModal(true);
                        } else {
                            routerErr.textContent = <?php echo json_encode(tr('js_no_provider', 'No single sign-on provider is set up for that email. Please contact your administrator.')); ?>;
                            routerErr.style.display = 'block';
                        }
                        contBtn.disabled = false;
                    }
                    if (contBtn) contBtn.addEventListener('click', resolve);
                    if (emailEl) emailEl.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); resolve(); } });
                })();
                </script>
            <?php else: ?>
                <!-- No SSO active: plain local username/password form inline -->
                <?php if ($error): ?>
                    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>
                <form method="POST" action="" autocomplete="off" id="localLoginForm">
                    <div class="form-group">
                        <label for="username"><?php echo htmlspecialchars(tr('username', 'Username')); ?></label>
                        <input type="text" id="username" name="username" required <?php echo $brandPreview ? '' : 'autofocus'; /* TRAP: see ssoEmail */ ?> autocomplete="off">
                    </div>
                    <div class="form-group">
                        <label for="password"><?php echo htmlspecialchars(tr('password', 'Password')); ?></label>
                        <input type="password" id="password" name="password" required autocomplete="off">
                    </div>
                    <?php if ($keepDays > 0): /* GH #443 */ ?>
                    <label class="keep-signed-in"><input type="checkbox" name="keep_signed_in" value="1"> <?php echo htmlspecialchars(($keepDays === 1 ? tr('keep_signed_in_one', 'Keep me signed in for 1 day') : tr('keep_signed_in', 'Keep me signed in for {days} days', ['days' => $keepDays]))); ?></label>
                    <?php endif; ?>
                    <button type="submit" class="login-button"><?php echo htmlspecialchars(tr('sign_in', 'Sign In')); ?></button>
                </form>
                <a href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>auth/forgot-password.php" class="forgot-link"><?php echo htmlspecialchars(tr('forgot', 'Forgot password?')); ?></a>
            <?php endif; ?>
        <?php endif; ?>

        <!--
            The way back to the self-service portal (discussion #82). The portal's
            own login has offered the reverse link to here since it was built; this
            side never did, so somebody who followed a bookmark or a link in an
            email to the wrong one of the two had no way across but the address bar.

            Deliberately OUTSIDE both branches above: it must show whether or not
            single sign-on is configured and whether or not local login is allowed,
            because a person on the wrong page cannot sign in here by ANY method
            and getting them to the right page is the whole point.
        -->
        <div class="portal-link">
            <a href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>self-service/login.php"><?php echo htmlspecialchars(tr('portal_link', 'Go to the Self-Service Portal')); ?></a>
        </div>
        <div class="powered-by"><a href="https://freeitsm.co.uk" target="_blank" rel="noopener"><?php echo htmlspecialchars(tr('powered_by', 'Powered by FreeITSM')); ?></a></div>
    </div>
<?php if ($brand && $brand['footer_text'] !== ''): ?>
    <div class="login-strip login-strip-footer"><?php echo htmlspecialchars($brand['footer_text']); ?></div>
<?php endif; ?>
<?php if ($brandPreview) { $previewDefaultHeading = tr('heading', 'ITSM Login'); require __DIR__ . '/../includes/branding_preview.php'; } ?>
</body>
</html>
