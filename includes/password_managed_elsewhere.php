<?php
/**
 * Is this account's password managed outside FreeITSM?
 *
 * Every analyst and every portal user signs in ONE way: with a FreeITSM password, or
 * through the one provider in their auth_provider_id. The sign-in pages enforce it both
 * ways ("strict isolation"): an account assigned to a provider is refused at the password
 * form (auth/login.php, api/self-service/login.php - or, for LDAP, checked against the
 * directory instead), and an account not assigned to a provider is refused by that
 * provider's SSO callback. So for an assigned account, the FreeITSM password is never
 * used, and "Change password" in My Account would change a password nothing accepts.
 *
 * Returns:
 *   'sso'       - signs in through single sign-on (OIDC, or any provider that is not a
 *                 directory, including one that has since been deleted or switched off -
 *                 the password form refuses those too)
 *   'directory' - signs in with their directory (LDAP / Active Directory) password
 *   null        - signs in with a FreeITSM password: change it here
 *
 * TRAP: a portal user linked to a CardDAV address book still signs in with a FreeITSM
 * password (userSignsInElsewhere() in includes/users.php) - null for them. Analysts have
 * no such exception: login.php refuses any analyst whose provider is not an enabled LDAP
 * one. Keep the two rules here in step with those two pages.
 *
 * Fails closed to null (today's behaviour: the form is offered) - a menu should never
 * break over this, and the endpoints still refuse a wrong current password.
 *
 * @param string $kind  'analyst' or 'user'
 * @param int    $id    analysts.id or users.id
 */
function passwordManagedElsewhere(PDO $conn, string $kind, int $id): ?string
{
    if ($id <= 0 || !in_array($kind, ['analyst', 'user'], true)) return null;
    $table = $kind === 'analyst' ? 'analysts' : 'users';
    try {
        $st = $conn->prepare("SELECT t.auth_provider_id, p.protocol
                                FROM {$table} t
                           LEFT JOIN auth_providers p ON p.id = t.auth_provider_id
                               WHERE t.id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return null;   // before Database Verification added auth_provider_id, or no providers table
    }
    if (!$row || (int)($row['auth_provider_id'] ?? 0) <= 0) return null;
    $protocol = strtolower((string)($row['protocol'] ?? ''));
    if ($kind === 'user' && $protocol === 'carddav') return null;   // the TRAP above
    return $protocol === 'ldap' ? 'directory' : 'sso';
}
