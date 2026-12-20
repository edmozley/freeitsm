<?php
/**
 * One row of sign-in history in system_logs (log_type 'login') - Reporting -> Logs ->
 * User logins. Never the password. Never fails the sign-in: a log that cannot be
 * written is reported to the server log and the sign-in carries on.
 *
 * The same row shape as auth/login.php's logLoginAttempt() (password, LDAP) and
 * includes/portal_login_guard.php's portalLoginLog() (the portal), plus:
 *   method    'sso' for single sign-on (GH #586) - absent on the older rows = password
 *   provider  the identity provider's name, as set up in System -> Single sign-on
 *   reason    why a sign-in was refused, in the words the person was shown
 *   portal    true for the self-service portal
 *
 * GH #586: single sign-on (OIDC) sign-ins were not recorded at all - an audit
 * (ISO 27001, TISAX) could not show who signed in to the service desk, or who was
 * refused, when every account used Entra.
 */
function loginLogWrite(PDO $conn, ?int $analystId, string $username, bool $success, array $extra = []): void
{
    try {
        $row = [
            'username'   => mb_substr($username !== '' ? $username : 'unknown', 0, 190),
            'success'    => $success,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'), 0, 500),
        ];
        foreach (['method', 'provider', 'reason'] as $k) {
            if (isset($extra[$k]) && (string)$extra[$k] !== '') $row[$k] = mb_substr((string)$extra[$k], 0, 300);
        }
        if (!empty($extra['portal'])) $row['portal'] = true;
        $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('login', ?, ?, UTC_TIMESTAMP())")
             ->execute([$analystId, json_encode($row)]);
    } catch (Throwable $e) {
        error_log('login log: ' . $e->getMessage());
    }
}
