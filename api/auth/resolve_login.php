<?php
/**
 * API: Resolve an email to a login method (for the email-first login router).
 * POST JSON { email, portal? }
 *
 * portal = 'analyst' (default) resolves against the analysts table;
 * portal = 'self-service' resolves against the self-service users table.
 *
 * Returns:
 *   { mode: 'sso', provider_id, provider_name }  — route straight to one IdP
 *   { mode: 'choose', providers: [{id,name}] }   — let the user pick (self-service,
 *                                                   multi-tenant, company has 2+ IdPs)
 *   { mode: 'local' }                             — email + password
 *
 * Resolution order (self-service): a per-user pin (the account is already
 * assigned to a provider) wins; then a provider whose "Email domains" list holds
 * the address's domain (GH #147, any install, never for an assigned account);
 * otherwise, on a multi-tenant install, route by the requester's company (email
 * domain), which may have 0, 1 or several IdPs.
 *
 * Deliberately returns 'local' for unknown emails too, so this endpoint does
 * not reveal whether a given email has an account.
 *
 * TRAP: on the PORTAL the answer depends on the address's DOMAIN, never on the one account
 *   (the analyst sign-in still routes the one account - see step 1 for why). It used
 *   to route an account pinned to a provider straight there while a made-up address
 *   at the same domain got the password form - so anyone could try addresses and
 *   learn which exist and which sign in with a provider. Now (1) asks: do the
 *   accounts at this domain all sign in with one provider? Then everybody at that
 *   domain, known or not, goes there. A mixed domain gets the password form, with the
 *   provider buttons on the same page for those who need them.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

$data   = json_decode(file_get_contents('php://input'), true);
$email  = strtolower(trim($data['email'] ?? ''));
$portal = ($data['portal'] ?? '') === 'self-service' ? 'self-service' : 'analyst';

$resp = ['mode' => 'local'];

if ($email !== '') {
    try {
        $conn = connectToDatabase();
        // Trying address after address is how the router was read for accounts: 60 look-ups
        // per network address in 10 minutes (room for an office behind one address), and the next just
        // answer 'local' (the password form, with the provider buttons beside it).
        require_once '../../includes/rate_guard.php';
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        if ($ip !== '' && !rateGuardTake($conn, 'login_router', $ip, 60, 10, 10)) {
            echo json_encode($resp);
            exit;
        }
        $ssoOn = (($conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'sso_enabled'")->fetchColumn()) ?: '0') === '1';
        if ($ssoOn) {
            // (1) Assigned provider, by domain — accounts already assigned to a provider route
            // straight there. (This is also what makes "mixed IdPs in one company"
            // automatic after the first login.) Each portal reads its own table.
            // protocol='oidc' throughout: only OIDC has somewhere to redirect to.
            // An account pinned to an LDAP provider deliberately falls through to
            // 'local' — they type their directory password into the ordinary form
            // and login.php checks it by bind. Routing them to 'sso' would send the
            // browser to the OIDC flow with no issuer URL to discover.
            //
            // Asked of the DOMAIN (see the TRAP at the top): the accounts at this address's
            // domain, grouped by the enabled OIDC provider each signs in with (NULL = the
            // password form: not assigned, or assigned to LDAP / a switched-off provider).
            // Exactly one group, and it is a provider: the whole domain signs in there.
            $at = strrpos($email, '@');
            $domain = $at !== false ? substr($email, $at + 1) : '';
            $row = null;
            $domainPinned = false;   // any account of the domain assigned to a provider (step 2)
            if ($domain !== '') {
                $like = '%@' . addcslashes($domain, '\\%_');
                $t   = $portal === 'self-service' ? 'users' : 'analysts';
                $ds = $conn->prepare("SELECT CASE WHEN p.enabled = 1 AND p.protocol = 'oidc' THEN p.id END AS pid,
                                             MAX(CASE WHEN p.enabled = 1 AND p.protocol = 'oidc' THEN p.display_name END) AS display_name,
                                             MAX(x.auth_provider_id IS NOT NULL) AS pinned
                                        FROM $t x LEFT JOIN auth_providers p ON p.id = x.auth_provider_id
                                       WHERE LOWER(x.email) LIKE ? AND x.is_active = 1
                                       GROUP BY pid");
                $ds->execute([$like]);
                $groups = $ds->fetchAll(PDO::FETCH_ASSOC);
                foreach ($groups as $g) if ((int)$g['pinned'] === 1) $domainPinned = true;
                if (count($groups) === 1 && $groups[0]['pid'] !== null) $row = $groups[0];
            }
            // The ONE exception, analysts only: an account assigned to a provider HIDDEN from the
            // analyst login's buttons (a pilot group - sso-analyst-button.php). The email box is
            // its only way in, so it is still routed by the account. Every provider with a button
            // is routed by domain like everything else - the account in a mixed domain uses its
            // button. What this exception can still tell is held back by the rate limit above.
            // System -> Single sign-on -> "Route pilot analysts by their email" switches it off
            // (sso_route_pilot_by_email = '0'): then nothing here depends on the one account, and
            // pilot analysts use the provider's own sign-in address. No row = on (the old behaviour).
            $pilotRouting = ($conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'sso_route_pilot_by_email'")->fetchColumn()) !== '0';
            if ($portal === 'analyst' && !$row && $pilotRouting) {
                $hidden = '';
                try { $conn->query("SELECT analyst_show_button FROM auth_providers LIMIT 0"); $hidden = ' AND p.analyst_show_button = 0'; }
                catch (Throwable $e) { $hidden = ' AND 0 = 1'; }   // no such column yet: no hidden providers
                $one = $conn->prepare("SELECT a.auth_provider_id AS pid, p.display_name FROM analysts a
                                         JOIN auth_providers p ON p.id = a.auth_provider_id
                                        WHERE LOWER(a.email) = ? AND a.is_active = 1 AND p.enabled = 1 AND p.protocol = 'oidc'$hidden LIMIT 1");
                $one->execute([$email]);
                $row = $one->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if ($row) {
                $resp = [
                    'mode'          => 'sso',
                    'provider_id'   => (int)$row['pid'],
                    'provider_name' => $row['display_name'],
                ];
            } elseif ($portal === 'self-service') {
                // (2) A provider's own "Email domains" list (GH #147) - on any
                // install, so a single-company portal can send @company.com
                // straight to Microsoft on a first visit.
                //
                // 🔴 Skipped for anyone already assigned to a provider. Step (1)
                // only matches ENABLED OIDC pins, so an account pinned to an LDAP
                // directory (or to a provider that has been switched off) lands
                // here - and sending a directory user to an identity provider
                // would strand them: the callback refuses an account assigned to
                // a different provider.
                // Domain-level too: skipped when ANY account of the domain is assigned to a
                // provider, whoever typed the address - asking of this one account told
                // outsiders which addresses are assigned.
                require_once '../../includes/sso_identity.php';
                $byDomain = $domainPinned ? null : ssoPortalProviderForEmail($conn, $email);
                if ($byDomain) {
                    $resp = [
                        'mode'          => 'sso',
                        'provider_id'   => $byDomain['id'],
                        'provider_name' => $byDomain['display_name'],
                    ];
                }

                // (3) Otherwise, on a multi-tenant install, route by the
                // requester's company (email domain). The company may have 0, 1
                // or several IdPs.
                require_once '../../includes/tenancy.php';
                if (!$byDomain && isMultiTenant($conn)) {
                    $tenantId = resolveTenantIdForAddress($conn, $email);
                    if ($tenantId !== null) {
                        $ps = $conn->prepare(
                            "SELECT id, display_name FROM auth_providers
                              WHERE tenant_id = ? AND enabled = 1 AND protocol = 'oidc'
                              ORDER BY sort_order, display_name"
                        );
                        $ps->execute([$tenantId]);
                        $provs = $ps->fetchAll(PDO::FETCH_ASSOC);
                        if (count($provs) === 1) {
                            $resp = [
                                'mode'          => 'sso',
                                'provider_id'   => (int)$provs[0]['id'],
                                'provider_name' => $provs[0]['display_name'],
                            ];
                        } elseif (count($provs) > 1) {
                            $resp = [
                                'mode'      => 'choose',
                                'providers' => array_map(function ($p) {
                                    return ['id' => (int)$p['id'], 'name' => $p['display_name']];
                                }, $provs),
                            ];
                        }
                        // 0 providers for this company → fall through to local.
                    }
                }
            }
        }
    } catch (Exception $e) {
        // Any failure -> fall back to local login.
    }
}

echo json_encode($resp);
