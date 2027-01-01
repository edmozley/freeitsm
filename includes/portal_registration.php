<?php
/**
 * Who may sign up for the self-service portal, and what happens to who may not
 * (5.12.0). Ed, 28 Nov 2026: a stranger could register and see the portal - its
 * knowledge, its forms - so registration now asks "is this address one we know?"
 *
 * THE RULE (portalRegistrationDecision), in order:
 *   1. An existing account an administrator already decided keeps that decision:
 *      approved -> in, declined -> refused, pending -> still waiting.
 *   2. An existing account whose company is known -> in. Somebody filed it (an
 *      analyst, or a company's own domain when it was made); on a single-company
 *      install every account has the Default company, so this is always true there.
 *   3. A domain on the approved list, or (when the tick is on) a company's own
 *      registered domain -> in.
 *   4. Anything else -> the setting: held for an administrator ('pending', the
 *      default) or refused outright ('refuse').
 *
 * WHERE IT IS ASKED
 *   - api/self-service/register.php     refuse -> refused before any email is sent
 *   - self-service/verify-email.php     pending -> the account is made, but held
 *   - api/self-service/reset_password.php  the same for an account with no company,
 *     so "Forgot password" is not a way round it (rule 2 lets every other one through)
 *
 * A held or declined account cannot sign in: requesterIsActive() (includes/functions.php)
 * answers no for it, and every portal sign-in path and page asks that.
 *
 * Every outcome is written to portal_registration_attempts - who, which address,
 * from where - and a held one rings the bell for administrators.
 *
 * @wiki Self-Service-Developer-Guide#who-may-sign-up
 */

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/rate_guard.php';

/** The two things an unapproved address can get. Anything else stored reads as 'pending'. */
const PORTAL_REGISTRATION_UNAPPROVED = ['pending', 'refuse'];

/** The limits on asking. Per IP: a sweep. Per address: someone else's inbox being filled. */
const PORTAL_REGISTRATION_LIMITS = [
    'ip'    => ['limit' => 10, 'window' => 60, 'block' => 60],
    'email' => ['limit' => 3,  'window' => 60, 'block' => 60],
];

/**
 * The settings, read and cleaned.
 *
 * @return array{domains: string[], company_domains: bool, unapproved: string}
 */
function portalRegistrationSettings(PDO $conn): array
{
    $raw = [];
    try {
        $s = $conn->query("SELECT setting_key, setting_value FROM system_settings
                            WHERE setting_key IN ('self_service_registration_domains', 'self_service_registration_company_domains', 'self_service_registration_unapproved')");
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $raw[$r['setting_key']] = (string)$r['setting_value'];
    } catch (Throwable $e) {}
    $unapproved = $raw['self_service_registration_unapproved'] ?? 'pending';
    return [
        'domains'         => portalRegistrationParseDomains($raw['self_service_registration_domains'] ?? ''),
        // Missing reads as ON - the same default Database Verification seeds.
        'company_domains' => ($raw['self_service_registration_company_domains'] ?? '1') !== '0',
        'unapproved'      => in_array($unapproved, PORTAL_REGISTRATION_UNAPPROVED, true) ? $unapproved : 'pending',
    ];
}

/**
 * A typed list of domains as a clean list: one per line or comma-separated, lower
 * case, a leading "@" dropped, anything that is not a domain thrown away.
 *
 * @return string[]
 */
function portalRegistrationParseDomains(string $text): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower($text)) as $d) {
        $d = ltrim(trim($d), '@');
        if ($d !== '' && preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d)) $out[$d] = true;
    }
    return array_keys($out);
}

/** The domain of an address, lower case; '' when there is none. */
function portalRegistrationDomain(string $email): string
{
    $at = strrpos($email, '@');
    return $at === false ? '' : strtolower(trim(substr($email, $at + 1)));
}

/**
 * Is this address's domain approved? On the list, or - with the tick on - a
 * company's registered domain. A freemail domain is approved only by being on the
 * list by name: a company "owning" gmail.com would let in the whole world.
 *
 * @return string|null  the reason ('approved_domain' / 'company_domain'), or null when not approved
 */
function portalRegistrationDomainApproved(PDO $conn, string $email, ?array $settings = null): ?string
{
    $settings ??= portalRegistrationSettings($conn);
    $domain = portalRegistrationDomain($email);
    if ($domain === '') return null;
    if (in_array($domain, $settings['domains'], true)) return 'approved_domain';
    if ($settings['company_domains']) {
        try {
            if (isFreemailDomain($conn, $domain)) return null;
            $s = $conn->prepare("SELECT 1 FROM tenant_domains WHERE domain = ? LIMIT 1");
            $s->execute([$domain]);
            if ($s->fetchColumn()) return 'company_domain';
        } catch (Throwable $e) {}
    }
    return null;
}

/**
 * Let in, hold, or refuse? See THE RULE at the top.
 *
 * @param string     $email     the address being registered (or reset)
 * @param array|null $existing  its users row (needs tenant_id, portal_approval), or null for a new address
 * @return array{0: string, 1: string}  [ 'ok' | 'pending' | 'refuse', reason ]
 */
function portalRegistrationDecision(PDO $conn, string $email, ?array $existing): array
{
    if ($existing) {
        // A requester marked as left never signs up again by registering - the same rule the
        // password reset and the sign-in apply (requesterIsActive). Checked first.
        // TRAP: is_active NULL means active (requesterActiveRow) - (int)NULL is 0, so test for NULL first.
        if (isset($existing['is_active']) && (int)$existing['is_active'] === 0) return ['refuse', 'left'];
        $held = (string)($existing['portal_approval'] ?? '');
        if ($held === 'approved') return ['ok', 'approved_before'];
        if ($held === 'declined') return ['refuse', 'declined_before'];
        if ($held === 'pending')  return ['pending', 'still_pending'];
        if (($existing['tenant_id'] ?? null) !== null) return ['ok', 'company_known'];
    }
    $settings = portalRegistrationSettings($conn);
    if ($why = portalRegistrationDomainApproved($conn, $email, $settings)) return ['ok', $why];
    return [$settings['unapproved'] === 'refuse' ? 'refuse' : 'pending', 'unapproved_domain'];
}

/**
 * The two columns portalRegistrationDecision() reads, for an existing account.
 * Before Database Verification has added portal_approval it is read as NULL.
 */
function portalRegistrationUserRow(PDO $conn, int $userId): ?array
{
    try {
        $s = $conn->prepare("SELECT id, tenant_id, portal_approval, is_active FROM users WHERE id = ?");
        $s->execute([$userId]);
    } catch (Throwable $e) {
        $s = $conn->prepare("SELECT id, tenant_id, NULL AS portal_approval, is_active FROM users WHERE id = ?");
        $s->execute([$userId]);
    }
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Write one attempt to the record. Never throws: the record must not be able to
 * stop a sign-up that is otherwise fine, and before Database Verification has
 * made the table there is simply no record.
 *
 * @param array $row  email, outcome, and any of display_name, route, reason, user_id
 */
function portalRegistrationLog(PDO $conn, array $row): ?int
{
    try {
        $email = mb_substr(strtolower(trim((string)($row['email'] ?? ''))), 0, 255);
        $conn->prepare("INSERT INTO portal_registration_attempts
                            (email, display_name, domain, ip_address, user_agent, route, outcome, reason, user_id, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([
                 $email,
                 isset($row['display_name']) ? mb_substr((string)$row['display_name'], 0, 255) : null,
                 mb_substr(portalRegistrationDomain($email), 0, 255) ?: null,
                 mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
                 mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
                 ($row['route'] ?? 'register') === 'reset' ? 'reset' : 'register',
                 (string)$row['outcome'],
                 isset($row['reason']) ? mb_substr((string)$row['reason'], 0, 32) : null,
                 !empty($row['user_id']) ? (int)$row['user_id'] : null,
             ]);
        return (int)$conn->lastInsertId();
    } catch (Throwable $e) {
        error_log('portal registration log: ' . $e->getMessage());
        return null;
    }
}

/**
 * Count this request against the limits and say whether it may go ahead. A request
 * over either limit is refused; the one that first reaches a limit is recorded
 * ('throttled'), the rest of the block is not - a sweep would otherwise fill the record.
 *
 * @param string $route  'register' or 'reset' - each has its own count
 * @return int  minutes to wait; 0 = go ahead
 */
function portalRegistrationThrottle(PDO $conn, string $route, string $email): int
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $scope = 'portal_' . ($route === 'reset' ? 'reset' : 'register');
    $wait = max(rateGuardBlockedMinutes($conn, $scope . '_ip', $ip), $email !== '' ? rateGuardBlockedMinutes($conn, $scope . '_email', $email) : 0);
    if ($wait > 0) return $wait;

    $L = PORTAL_REGISTRATION_LIMITS;
    $byIp    = $ip !== '' && rateGuardHit($conn, $scope . '_ip', $ip, $L['ip']['limit'], $L['ip']['window'], $L['ip']['block']);
    $byEmail = $email !== '' && rateGuardHit($conn, $scope . '_email', $email, $L['email']['limit'], $L['email']['window'], $L['email']['block']);
    if ($byIp || $byEmail) {
        portalRegistrationLog($conn, ['email' => $email, 'route' => $route, 'outcome' => 'throttled', 'reason' => $byIp ? 'ip_limit' : 'email_limit']);
    }
    // The request that reached the limit still goes ahead; the next one waits.
    return 0;
}

/**
 * Ring the bell for every active administrator: somebody is waiting. Every one is
 * keyed to the same entity, so a busy morning is one row with a count, not twenty.
 * Never throws.
 */
function portalRegistrationTellAdmins(PDO $conn, string $email): void
{
    try {
        require_once __DIR__ . '/services/notifications.php';
        // The bell words the event itself (common.notifications.event.portal.registration_pending,
        // in the administrator's own language); title and body are data - the
        // page's name, as help.unanswered does, and the address.
        $admins = $conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND COALESCE(is_active, 1) = 1")->fetchAll(PDO::FETCH_COLUMN);
        $languages = NotificationsService::languages($conn, $admins);
        foreach ($admins as $id) {
            NotificationsService::notify($conn, [
                'analyst_id' => (int)$id, 'event_type' => 'portal.registration_pending',
                'entity_type' => 'portal_registration', 'entity_id' => 1,
                'title' => I18n::tFor($languages[$id] ?? 'en', 'system.security.reg_heading'),
                'body'  => mb_substr($email, 0, 500),
                'actor_name' => null,
            ]);
        }
    } catch (Throwable $e) {
        error_log('portal registration bell: ' . $e->getMessage());
    }
}

/**
 * The accounts waiting, oldest first, each with the attempt that put it there.
 * For System -> Security.
 */
function portalRegistrationPending(PDO $conn): array
{
    $rows = $conn->query("SELECT u.id, u.email, u.display_name, u.tenant_id, u.created_at,
                                 (SELECT a.created_at FROM portal_registration_attempts a WHERE a.user_id = u.id AND a.outcome = 'pending' ORDER BY a.id DESC LIMIT 1) AS asked_at,
                                 (SELECT a.ip_address FROM portal_registration_attempts a WHERE a.user_id = u.id AND a.outcome = 'pending' ORDER BY a.id DESC LIMIT 1) AS ip_address,
                                 (SELECT a.route FROM portal_registration_attempts a WHERE a.user_id = u.id AND a.outcome = 'pending' ORDER BY a.id DESC LIMIT 1) AS route
                            FROM users u WHERE u.portal_approval = 'pending' ORDER BY u.id")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'email' => (string)$r['email'], 'display_name' => (string)($r['display_name'] ?? ''),
        'tenant_id' => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null,
        'asked_at' => $r['asked_at'] ?: $r['created_at'], 'ip_address' => (string)($r['ip_address'] ?? ''),
        'route' => (string)($r['route'] ?? 'register'),
    ], $rows);
}

/**
 * The record, newest first, with who decided. For System -> Security.
 *
 * @param int $limit  rows to return (1-500)
 */
function portalRegistrationRecent(PDO $conn, int $limit = 100): array
{
    $limit = max(1, min(500, $limit));
    $rows = $conn->query("SELECT a.id, a.email, a.display_name, a.domain, a.ip_address, a.user_agent, a.route, a.outcome, a.reason,
                                 a.user_id, a.decision, a.decided_at, a.created_at, an.full_name AS decided_by_name
                            FROM portal_registration_attempts a
                       LEFT JOIN analysts an ON an.id = a.decided_by
                        ORDER BY a.id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'email' => (string)$r['email'], 'display_name' => (string)($r['display_name'] ?? ''),
        'domain' => (string)($r['domain'] ?? ''), 'ip_address' => (string)($r['ip_address'] ?? ''),
        'user_agent' => (string)($r['user_agent'] ?? ''), 'route' => (string)$r['route'], 'outcome' => (string)$r['outcome'],
        'reason' => (string)($r['reason'] ?? ''), 'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null,
        'decision' => $r['decision'], 'decided_at' => $r['decided_at'], 'decided_by_name' => $r['decided_by_name'],
        'created_at' => $r['created_at'],
    ], $rows);
}

/**
 * An administrator's Approve or Decline on a waiting account.
 *
 * Approve may also file the person under a company (multi-company installs), which
 * is what decides the knowledge and forms they see - checked against the companies
 * this administrator may assign. Decline keeps the account (its tickets, if any, are
 * still theirs) but it can never sign in; an administrator can approve it later.
 *
 * @param string   $decision  'approved' or 'declined'
 * @param int|null $tenantId  approve only: the company to file them under, or null to leave it
 * @return array{ok: bool, error?: string}
 */
function portalRegistrationDecide(PDO $conn, int $userId, string $decision, int $analystId, ?int $tenantId = null): array
{
    if (!in_array($decision, ['approved', 'declined'], true)) return ['ok' => false, 'error' => 'bad_decision'];
    $s = $conn->prepare("SELECT id, portal_approval FROM users WHERE id = ?");
    $s->execute([$userId]);
    $u = $s->fetch(PDO::FETCH_ASSOC);
    if (!$u || !in_array($u['portal_approval'], ['pending', 'declined', 'approved'], true)) return ['ok' => false, 'error' => 'not_held'];
    if ($decision === 'approved' && $tenantId !== null && !analystCanAssignTenant($conn, $analystId, $tenantId)) {
        return ['ok' => false, 'error' => 'company'];
    }

    $conn->beginTransaction();
    try {
        $conn->prepare("UPDATE users SET portal_approval = ? WHERE id = ?")->execute([$decision, $userId]);
        if ($decision === 'approved' && $tenantId !== null) {
            $conn->prepare("UPDATE users SET tenant_id = ? WHERE id = ?")->execute([$tenantId, $userId]);
        }
        // The decision goes on the attempt that asked, so the record reads "held, then
        // approved by X". Only the latest undecided one: an older one stays as it was.
        $conn->prepare("UPDATE portal_registration_attempts SET decision = ?, decided_by = ?, decided_at = UTC_TIMESTAMP()
                         WHERE user_id = ? AND outcome = 'pending' AND decision IS NULL ORDER BY id DESC LIMIT 1")
             ->execute([$decision, $analystId, $userId]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollBack();
        throw $e;
    }
    return ['ok' => true];
}

/** Thrown by verify-email.php to leave the sign-in path once an account is held - not an error. */
class PortalRegistrationHeld extends Exception {}
