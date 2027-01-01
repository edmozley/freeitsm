<?php
/**
 * Ends a portal sign-in on its next request - page OR endpoint - when the requester
 * may no longer use it:
 *
 *   - marked as left, or held / declined by an administrator (requesterIsActive());
 *   - their password has changed since this session signed in (someone reset it, or
 *     they changed it in another browser) - the session may be the very thing the
 *     change was meant to shut out.
 *
 * Portal pages always checked the first (self-service/includes/auth.php), but the
 * portal's API endpoints only asked "is somebody signed in?", so a requester marked
 * as left kept reading and writing through them. Running here, from functions.php on
 * every request, nothing has to remember to call it - the same shape as
 * analyst_active_gate.php for analysts.
 *
 * The password check: at sign-in the session keeps a fingerprint of the account's
 * password hash (portalSessionMark()); each request compares it with the account's
 * current one. A session from before this shipped has none, and gets one the first
 * time it is seen. The fingerprint is a hash OF the hash, cut short - the session
 * file never holds anything a password could be checked against.
 *
 * TRAP: it must not sign out on a database error - a failed lookup is not evidence
 *   that anybody left (as analyst_active_gate.php). And only the PORTAL identity is
 *   ended: a browser can hold an analyst session too, which stays.
 */

/** A short fingerprint of a password hash ('' for none - a single sign-on account). */
function portalPasswordFingerprint(?string $passwordHash): string
{
    return substr(hash('sha256', 'portal-session|' . (string)$passwordHash), 0, 32);
}

/** Remember, in this session, which password it signed in with. Call at every portal sign-in. */
function portalSessionMark(PDO $conn, int $userId): void
{
    try {
        $s = $conn->prepare("SELECT password_hash FROM users WHERE id = ?");
        $s->execute([$userId]);
        $h = $s->fetchColumn();
        if ($h !== false) $_SESSION['ss_pw_fp'] = portalPasswordFingerprint($h);
    } catch (Throwable $e) {
        error_log('portalSessionMark: ' . $e->getMessage());
    }
}

/** Ends the portal sign-in of a requester who may no longer use it, and stops an API request. */
function enforcePortalStillValid(): void
{
    if (PHP_SAPI === 'cli' || empty($_SESSION['ss_user_id']) || !defined('DB_SERVER')) return;
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    // The sign-in and sign-out steps themselves: a stale session can always leave, or sign in afresh.
    if (in_array($script, ['login.php', 'logout.php', 'verify_login_otp.php', 'verify-email.php', 'oidc_callback.php'], true)) return;

    $userId = (int)$_SESSION['ss_user_id'];
    try {
        $conn = connectToDatabase();
        $s = $conn->prepare("SELECT password_hash FROM users WHERE id = ?");
        $s->execute([$userId]);
        $hash = $s->fetchColumn();
        $active = $hash !== false && requesterIsActive($conn, $userId);
        $hold = $hash !== false ? requesterPortalHold($conn, $userId) : null;
    } catch (Throwable $e) {
        return;   // see the TRAP above
    }
    $fp = $hash !== false ? portalPasswordFingerprint($hash) : '';
    $changed = isset($_SESSION['ss_pw_fp']) && $hash !== false && !hash_equals((string)$_SESSION['ss_pw_fp'], $fp);
    if ($active && !$changed) {
        if (!isset($_SESSION['ss_pw_fp'])) {   // first sight of a session from before this shipped
            if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) { @session_start(); $reopened = true; }
            $_SESSION['ss_pw_fp'] = $fp;
            if (!empty($reopened)) session_write_close();
        }
        return;
    }

    // End the portal identity only. Most endpoints open the session read_and_close, so
    // reopen it to make the change stick rather than just refusing this one request.
    if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) @session_start();
    unset($_SESSION['ss_user_id'], $_SESSION['ss_user_name'], $_SESSION['ss_user_email'], $_SESSION['ss_pw_fp']);
    $_SESSION['sso_error'] = $changed
        ? 'Your password has been changed, so you have been signed out. Please sign in again.'
        : ($hold ? requesterPortalHoldMessage($hold) : 'Your account is no longer active. Contact the service desk if you think this is a mistake.');

    $isApi = str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/')
          || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    if ($isApi) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Not authenticated']);
        exit;
    }
    // A page: self-service/includes/auth.php now finds nobody signed in and sends them to
    // the sign-in page, which shows sso_error.
}
