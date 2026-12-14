<?php
/**
 * The way back in when single sign-on locks everyone out (GH #561).
 *
 * Two pieces, shared by the login page, System -> Single Sign-On and
 * System -> Security overview:
 *
 *  - localLoginForced(): the server-side recovery switch. FREEITSM_FORCE_LOCAL_LOGIN
 *    in db_config.php (a hand install), or FREEITSM_FORCE_LOCAL_LOGIN=1 in the
 *    container's environment (docker/config.php turns it into the constant). While
 *    it is set, the login page opens on the password form and an ACTIVE
 *    ADMINISTRATOR may sign in with their FreeITSM password even if their account
 *    was moved onto single sign-on. Nobody else gains anything.
 *
 *  - localLoginAdminCount(): how many active administrators can sign in with a
 *    FreeITSM password today - not assigned to any sign-in provider. That is
 *    who "Allow local login = off" still lets in, so System -> Single Sign-On
 *    shows it next to the switch.
 *
 * Why a file switch and not a setting: the setting lives in the database, and
 * the database is exactly what a locked-out administrator cannot change from
 * the browser. Only someone with access to the server can set this, so it
 * opens nothing an attacker on the web could reach.
 *
 * TRAP: never let the switch widen sign-in beyond administrators, or skip the
 *       password check, lockout or IP ban - it shows the form, it does not
 *       vouch for anyone.
 */

/**
 * Is the server-side recovery switch on? (db_config.php or the Docker environment.)
 */
function localLoginForced(): bool
{
    return defined('FREEITSM_FORCE_LOCAL_LOGIN') && FREEITSM_FORCE_LOCAL_LOGIN;
}

/**
 * Active administrators who can sign in with a FreeITSM password right now:
 * not assigned to an SSO or directory provider. Null when it cannot be counted.
 */
function localLoginAdminCount(PDO $conn): ?int
{
    try {
        return (int)$conn->query(
            "SELECT COUNT(*) FROM analysts
              WHERE is_active = 1 AND is_admin = 1
                AND (auth_provider_id IS NULL OR auth_provider_id = 0)"
        )->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}
