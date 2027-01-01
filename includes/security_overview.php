<?php
/**
 * System -> Security overview: every way someone outside can reach this FreeITSM, as facts.
 *
 * securityOverview() returns the "doors", one per way in, each:
 *   key       stable id (system.secover.door.<key> names it; #door-<key> on the page)
 *   group     signin | portal | apps | links | callins (SECURITY_OVERVIEW_GROUPS, in page order)
 *   state     'always' (cannot be switched off - it is FreeITSM's front door), 'on' or 'off'
 *   facts     sentences, already translated: how many keys, links, channels...
 *   guards    what protects it, as configured now
 *   warn      what is worth a second look (amber) - only what can be read safely. Each is a
 *             sentence, or ['text' => ..., 'items' => [['name' => ..., 'url' => ...]], 'more' => n]
 *             naming WHICH (the first 10 and how many more), each linking to where it is fixed.
 *             TRAP: names only - never a secret link, a token or a key (secoverItems()).
 *   settings  where it is set up, relative to the app root (or null)
 *   log       where its activity is recorded (or null when nothing records it)
 *   (its endpoints: securityOverviewDoorFiles())
 * and 'bans': addresses blocked right now - the sign-in IP ban, the portal's, and the API's.
 *
 * READ ONLY. Every door reads in its own try: a table not there yet (before Database
 * Verification) gives that door a "could not be read" line, never a broken page.
 *
 * TRAP: a door's guards must say what the CODE does, not what a setting's name suggests - this
 *   page is where an administrator decides whether something is safe. When a protection changes,
 *   change its door here, and the help (system/help/security-overview.php).
 *
 * @wiki Security-Overview
 */

const SECURITY_OVERVIEW_GROUPS = ['signin', 'portal', 'apps', 'links', 'callins'];

/** A translated sentence from system.secover.<key>. */
function secoverT(string $key, array $p = []): string { return t('system.secover.' . $key, $p); }

/** A system_settings value, or $default. */
function secoverSetting(PDO $conn, string $key, ?string $default = null): ?string
{
    static $all = null;
    if ($all === null) {
        $all = [];
        try { $all = $conn->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll(PDO::FETCH_KEY_PAIR); } catch (Throwable $e) {}
    }
    return array_key_exists($key, $all) && $all[$key] !== null ? (string)$all[$key] : $default;
}

/** One number from SQL, or null when it cannot be read. */
function secoverCount(PDO $conn, string $sql, array $params = []): ?int
{
    try { $s = $conn->prepare($sql); $s->execute($params); return (int)$s->fetchColumn(); }
    catch (Throwable $e) { return null; }
}

/**
 * An amber line that names its items: [text, items (first 10: name + url), more].
 * $sql must SELECT id, name. TRAP: names only - never a token, key or secret link.
 */
function secoverItems(PDO $conn, string $textKey, string $sql, array $params, callable $url, array $textParams = []): array
{
    $rows = [];
    try { $s = $conn->prepare($sql); $s->execute($params); $rows = $s->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    $items = array_map(fn($r) => ['name' => (string)($r['name'] ?? '') !== '' ? (string)$r['name'] : '#' . $r['id'], 'url' => $url((int)$r['id'])], array_slice($rows, 0, 10));
    return ['text' => secoverT($textKey, $textParams + ['n' => count($rows)]), 'items' => $items, 'more' => max(0, count($rows) - 10)];
}

/** The whole page's data. */
function securityOverview(PDO $conn): array
{
    $doors = [];
    foreach (['secoverAnalystLogin', 'secoverSso', 'secoverAnalystReset', 'secoverPortalLogin', 'secoverPortalRegister',
              'secoverRestApi', 'secoverMcp', 'secoverAgents', 'secoverIntegrationsIn', 'secoverExtension',
              'secoverCalendarFeeds', 'secoverCsat', 'secoverLmsTests', 'secoverWebchat',
              'secoverMessaging', 'secoverGraph', 'secoverCron'] as $fn) {
        $d = ['facts' => [], 'guards' => [], 'warn' => [], 'settings' => null, 'log' => null, 'state' => 'on'];
        try {
            $d = $fn($conn) + $d;
        } catch (Throwable $e) {
            error_log("security overview ($fn): " . $e->getMessage());
            $d = ['key' => secoverKeyOf($fn), 'group' => secoverGroupOf($fn), 'state' => 'on', 'facts' => [secoverT('could_not_read')]] + $d;
        }
        $doors[] = $d;
    }
    return ['doors' => $doors, 'bans' => secoverBans($conn)];
}

/** Door keys and groups by function, for the fallback row and the coverage test. */
function secoverDoorIndex(): array
{
    return [
        'secoverAnalystLogin' => ['analyst_login', 'signin'], 'secoverSso' => ['sso', 'signin'], 'secoverAnalystReset' => ['analyst_reset', 'signin'],
        'secoverPortalLogin' => ['portal_login', 'portal'], 'secoverPortalRegister' => ['portal_register', 'portal'],
        'secoverRestApi' => ['rest_api', 'apps'], 'secoverMcp' => ['mcp', 'apps'], 'secoverAgents' => ['agents', 'apps'],
        'secoverIntegrationsIn' => ['integrations_in', 'apps'], 'secoverExtension' => ['extension', 'apps'],
        'secoverCalendarFeeds' => ['calendar_feeds', 'links'], 'secoverCsat' => ['csat', 'links'], 'secoverLmsTests' => ['lms_tests', 'links'],
        'secoverWebchat' => ['webchat', 'links'], 'secoverMessaging' => ['messaging', 'callins'], 'secoverGraph' => ['graph', 'callins'],
        'secoverCron' => ['cron', 'callins'],
    ];
}
function secoverKeyOf(string $fn): string { return secoverDoorIndex()[$fn][0] ?? $fn; }
function secoverGroupOf(string $fn): string { return secoverDoorIndex()[$fn][1] ?? 'apps'; }

/**
 * The endpoints each door covers - tests/security-overview-coverage.php checks that every endpoint
 * reachable without the module check belongs to a door here or to securityOverviewSessionOnly().
 * No database: the test runs in CI.
 */
function securityOverviewDoorFiles(): array
{
    return [
        'analyst_login' => ['auth/', 'api/auth/resolve_login.php', 'api/auth/request_password_reset.php', 'api/auth/reset_password.php', 'api/myaccount/verify_login_otp.php'],
        'sso' => ['api/auth/oidc_login.php', 'api/auth/oidc_callback.php'],
        'analyst_reset' => ['auth/forgot-password.php', 'auth/reset-password.php'],
        'portal_login' => ['self-service/', 'api/self-service/'],
        'portal_register' => [],
        'rest_api' => ['api/v1/'],
        'mcp' => ['api/mcp/', 'api/oauth/', 'oauth/'],
        'agents' => ['api/external/system-info/', 'api/external/device-manager/', 'api/external/software-inventory/'],
        'integrations_in' => ['api/external/3cx/', 'api/external/zabbix/'],
        'extension' => ['api/watchtower/get_dashboard_ext.php'],
        'calendar_feeds' => ['api/calendar/feed.php', 'api/tickets/schedule_feed.php'],
        'csat' => ['tickets/csat/'],
        'lms_tests' => ['api/lms/test_public.php', 'lms/test.php'],
        'webchat' => ['api/webchat/'],
        'messaging' => ['api/messaging/webhook.php', 'api/messaging/media.php'],
        'graph' => ['api/calendar/graph_notify.php'],
        'cron' => ['cron/'],
    ];
}

/**
 * Endpoints reachable without the module check that still need a normal signed-in session
 * (an analyst's or a portal user's) - not ways in from outside, so no door. Each with why.
 * tests/security-overview-coverage.php makes every other such endpoint belong to a door.
 */
function securityOverviewSessionOnly(): array
{
    return [
        'api/myaccount/'      => 'an analyst\'s own profile, password and MFA - signed in',
        'api/help_assistant/' => 'the in-app help assistant - signed-in analysts',
        'api/system/'         => 'System pages and every analyst\'s own preferences - signed in (System APIs check admin themselves)',
        'api/forms/'          => 'form lookups - signed in',
        'api/documents/'      => 'documents - signed in (analyst or portal)',
        'api/notifications/'  => 'the bell - signed in',
        'api/reporting/'      => 'Reporting - signed in',
        'api/settings/'       => 'System settings - signed-in administrators',
        'api/knowledge/'      => 'Knowledge files - signed in (analyst or portal)',
        'api/tickets/log_ticket_audit.php'   => 'ticket audit trail - signed in',
        'api/tickets/list_timezones.php'     => 'a list of time zones - signed in',
        'api/table-views/'    => 'saved table views - signed in',
        'api/talk/'           => 'Talk - signed-in analysts',
        'api/people/photo.php' => 'profile photos - signed-in analysts who may see that person (discussion #545)',
    ];
}

/* ─── Signing in ──────────────────────────────────────────────────────────── */

function secoverAnalystLogin(PDO $conn): array
{
    $d = ['key' => 'analyst_login', 'group' => 'signin', 'state' => 'always', 'settings' => 'system/security/#lockout', 'log' => 'reporting/logs/logins/'];
    $active = secoverCount($conn, 'SELECT COUNT(*) FROM analysts WHERE is_active = 1');
    $mfa = secoverCount($conn, 'SELECT COUNT(*) FROM analysts WHERE is_active = 1 AND totp_enabled = 1');
    $admins = secoverCount($conn, 'SELECT COUNT(*) FROM analysts WHERE is_active = 1 AND is_admin = 1');
    $adminsNoMfa = secoverCount($conn, 'SELECT COUNT(*) FROM analysts WHERE is_active = 1 AND is_admin = 1 AND (totp_enabled = 0 OR totp_enabled IS NULL)');
    if ($active !== null) $d['facts'][] = secoverT('f.analysts', ['n' => $active, 'mfa' => (int)$mfa]);
    $locked = secoverCount($conn, 'SELECT COUNT(*) FROM analysts WHERE locked_until > UTC_TIMESTAMP()');
    if ($locked) $d['facts'][] = secoverT('f.locked_now', ['n' => $locked]);
    $keep = (int)secoverSetting($conn, 'keep_signed_in_days', '0');
    if (in_array($keep, [1, 7, 14, 30], true)) {
        $d['facts'][] = secoverT('f.keep_signed_in', ['days' => $keep, 'n' => (int)secoverCount($conn, 'SELECT COUNT(*) FROM analyst_login_tokens WHERE expires_datetime > UTC_TIMESTAMP()')]);
    }

    $maxFailed = (int)secoverSetting($conn, 'max_failed_logins', '0');
    $d['guards'][] = $maxFailed > 0 ? secoverT('g.lockout', ['n' => $maxFailed, 'mins' => (int)secoverSetting($conn, 'lockout_duration_minutes', '30')]) : secoverT('g.lockout_off');
    $maxIp = (int)secoverSetting($conn, 'max_ip_attempts', '0');
    $d['guards'][] = $maxIp > 0 ? secoverT('g.ipban', ['n' => $maxIp]) : secoverT('g.ipban_off');
    $d['guards'][] = secoverT('g.mfa_per_person');
    require_once __DIR__ . '/local_login_recovery.php';
    if (secoverSetting($conn, 'local_login_enabled', '1') === '0') {
        $d['guards'][] = secoverT('g.local_off');
        // GH #561: "admins only" is no way back in when no admin has a password to use.
        if (localLoginAdminCount($conn) === 0) $d['warn'][] = secoverT('w.local_off_no_admin');
    }
    // GH #561: the server-side recovery switch is for getting back in, never to leave on.
    if (localLoginForced()) $d['warn'][] = secoverT('w.force_local');
    if ($maxFailed <= 0) $d['warn'][] = secoverT('w.lockout_off');
    if ($maxIp <= 0) $d['warn'][] = secoverT('w.ipban_off');
    if ($adminsNoMfa) $d['warn'][] = secoverItems($conn, 'wl.admins_no_mfa',
        'SELECT id, full_name AS name FROM analysts WHERE is_active = 1 AND is_admin = 1 AND (totp_enabled = 0 OR totp_enabled IS NULL) ORDER BY full_name',
        [], fn($id) => 'system/analysts/?edit=' . $id, ['of' => (int)$admins]);
    $mustChange = secoverCount($conn, 'SELECT COUNT(*) FROM analysts WHERE is_active = 1 AND must_change_password = 1');
    if ($mustChange) $d['warn'][] = secoverItems($conn, 'wl.must_change',
        'SELECT id, full_name AS name FROM analysts WHERE is_active = 1 AND must_change_password = 1 ORDER BY full_name',
        [], fn($id) => 'system/analysts/?edit=' . $id);
    return $d;
}

function secoverSso(PDO $conn): array
{
    $d = ['key' => 'sso', 'group' => 'signin', 'settings' => 'system/sso/', 'log' => 'reporting/logs/logins/'];
    $oidc = secoverCount($conn, "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'oidc'");
    $ldap = secoverCount($conn, "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'ldap'");
    $ssoOn = secoverSetting($conn, 'sso_enabled', '0') === '1';
    $d['state'] = (($ssoOn && $oidc) || $ldap) ? 'on' : 'off';
    $d['facts'][] = secoverT('f.sso', ['oidc' => (int)$oidc, 'ldap' => (int)$ldap]);
    if ($oidc && !$ssoOn) $d['facts'][] = secoverT('f.sso_master_off');
    // The one answer of the email box that depends on the person (api/auth/resolve_login.php):
    // System -> Single sign-on -> Route pilot analysts by their email. No row = on.
    if ($ssoOn && $oidc) {
        $hidden = secoverCount($conn, "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'oidc' AND analyst_show_button = 0");
        if (secoverSetting($conn, 'sso_route_pilot_by_email', '1') === '0') $d['facts'][] = secoverT('f.sso_pilot_off');
        elseif ($hidden)                                                     $d['facts'][] = secoverT('f.sso_pilot_on', ['n' => $hidden]);
        elseif ($hidden !== null)                                            $d['facts'][] = secoverT('f.sso_pilot_none');
    }
    $d['guards'][] = secoverT('g.oidc');
    $d['guards'][] = secoverT('g.sso_router');
    $noTls = secoverCount($conn, "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'ldap' AND (ldap_encryption IS NULL OR ldap_encryption = '' OR ldap_encryption = 'none')");
    if ($noTls) $d['warn'][] = secoverItems($conn, 'wl.ldap_no_tls',
        "SELECT id, display_name AS name FROM auth_providers WHERE enabled = 1 AND protocol = 'ldap' AND (ldap_encryption IS NULL OR ldap_encryption = '' OR ldap_encryption = 'none') ORDER BY display_name",
        [], fn($id) => 'system/sso/provider.php?id=' . $id);
    $noGroup = secoverCount($conn, "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'ldap'
                                     AND COALESCE(ldap_analyst_group, '') = '' AND COALESCE(ldap_user_group, '') = ''");
    if ($noGroup) $d['warn'][] = secoverItems($conn, 'wl.ldap_no_group',
        "SELECT id, display_name AS name FROM auth_providers WHERE enabled = 1 AND protocol = 'ldap'
            AND COALESCE(ldap_analyst_group, '') = '' AND COALESCE(ldap_user_group, '') = '' ORDER BY display_name",
        [], fn($id) => 'system/sso/provider.php?id=' . $id);
    $http = secoverCount($conn, "SELECT COUNT(*) FROM auth_providers WHERE enabled = 1 AND protocol = 'oidc' AND issuer_url NOT LIKE 'https://%'");
    if ($http) $d['warn'][] = secoverItems($conn, 'wl.oidc_http',
        "SELECT id, display_name AS name FROM auth_providers WHERE enabled = 1 AND protocol = 'oidc' AND issuer_url NOT LIKE 'https://%' ORDER BY display_name",
        [], fn($id) => 'system/sso/#providers');
    return $d;
}

function secoverAnalystReset(PDO $conn): array
{
    $d = ['key' => 'analyst_reset', 'group' => 'signin', 'state' => 'always', 'settings' => 'system/security/#passwords', 'log' => null];
    $live = secoverCount($conn, 'SELECT COUNT(*) FROM password_reset_tokens WHERE used = 0 AND expires_datetime > UTC_TIMESTAMP()');
    if ($live !== null) $d['facts'][] = secoverT('f.reset_links', ['n' => $live]);
    $d['guards'][] = secoverT('g.reset_link');
    $d['guards'][] = secoverT('g.reset_throttle');
    return $d;
}

/* ─── The self-service portal ─────────────────────────────────────────────── */

function secoverPortalLogin(PDO $conn): array
{
    $d = ['key' => 'portal_login', 'group' => 'portal', 'state' => 'always', 'settings' => 'system/security/#lockout', 'log' => 'reporting/logs/logins/'];
    $users = secoverCount($conn, "SELECT COUNT(*) FROM users WHERE password_hash IS NOT NULL AND password_hash <> ''");
    $mfa = secoverCount($conn, 'SELECT COUNT(*) FROM users WHERE totp_enabled = 1');
    if ($users !== null) $d['facts'][] = secoverT('f.portal_users', ['n' => $users, 'mfa' => (int)$mfa]);
    $maxFailed = (int)secoverSetting($conn, 'max_failed_logins', '0');
    $d['guards'][] = $maxFailed > 0 ? secoverT('g.lockout', ['n' => $maxFailed, 'mins' => (int)secoverSetting($conn, 'lockout_duration_minutes', '30')]) : secoverT('g.lockout_off');
    $maxIp = (int)secoverSetting($conn, 'max_ip_attempts', '0');
    $d['guards'][] = $maxIp > 0 ? secoverT('g.ipban', ['n' => $maxIp]) : secoverT('g.ipban_off');
    $d['guards'][] = secoverT('g.mfa_per_person');
    $d['guards'][] = secoverT('g.portal_reset');
    if ($maxFailed <= 0) $d['warn'][] = secoverT('w.lockout_off');
    if ($maxIp <= 0) $d['warn'][] = secoverT('w.ipban_off');
    return $d;
}

function secoverPortalRegister(PDO $conn): array
{
    $on = secoverSetting($conn, 'self_service_registration_enabled', '0') === '1';
    $d = ['key' => 'portal_register', 'group' => 'portal', 'state' => $on ? 'on' : 'off',
          'settings' => 'system/security/#self-registration', 'log' => 'system/security/#portal-registrations'];
    if ($on) {
        $pending = secoverCount($conn, "SELECT COUNT(*) FROM portal_registration_attempts WHERE outcome = 'pending' AND decision IS NULL");
        if ($pending) $d['facts'][] = secoverT('f.reg_pending', ['n' => $pending]);
        $d['guards'][] = secoverT('g.reg_verify');
        $d['guards'][] = secoverT('g.reg_throttle');
        $d['guards'][] = secoverSetting($conn, 'self_service_registration_unapproved', 'pending') === 'refuse' ? secoverT('g.reg_refuse') : secoverT('g.reg_pending');
    }
    return $d;
}

/* ─── Apps and machines ───────────────────────────────────────────────────── */

function secoverRestApi(PDO $conn): array
{
    $live = "k.active = 1 AND (k.expires_at IS NULL OR k.expires_at > UTC_TIMESTAMP())";
    $n = secoverCount($conn, "SELECT COUNT(*) FROM api_keys k WHERE $live");
    $d = ['key' => 'rest_api', 'group' => 'apps', 'state' => $n ? 'on' : 'off', 'settings' => 'system/api/', 'log' => 'system/api/?tab=activity'];
    $d['facts'][] = secoverT('f.api_keys', ['n' => (int)$n]);
    if ($n) {
        $admin = (int)secoverCount($conn, "SELECT COUNT(*) FROM api_keys k JOIN analysts a ON a.id = k.analyst_id WHERE $live AND a.is_admin = 1");
        $adminOpen = (int)secoverCount($conn, "SELECT COUNT(*) FROM api_keys k JOIN analysts a ON a.id = k.analyst_id WHERE $live AND a.is_admin = 1 AND COALESCE(k.allowed_ips, '') = ''");
        $noExpiry = (int)secoverCount($conn, "SELECT COUNT(*) FROM api_keys k WHERE k.active = 1 AND k.expires_at IS NULL");
        $anywhere = (int)secoverCount($conn, "SELECT COUNT(*) FROM api_keys k WHERE $live AND COALESCE(k.allowed_ips, '') = ''");
        $d['facts'][] = secoverT('f.api_keys_detail', ['admin' => $admin, 'anywhere' => $anywhere, 'noexpiry' => $noExpiry]);
        $policy = secoverSetting($conn, 'api_admin_keys', 'allow');
        if ($adminOpen && $policy === 'allow') $d['warn'][] = secoverItems($conn, 'wl.admin_keys_open',
            "SELECT k.id, k.name FROM api_keys k JOIN analysts a ON a.id = k.analyst_id WHERE $live AND a.is_admin = 1 AND COALESCE(k.allowed_ips, '') = '' ORDER BY k.name",
            [], fn($id) => 'system/api/');
    }
    $d['guards'][] = secoverT('g.api_hashed');
    require_once __DIR__ . '/api_security.php';
    $s = apiSecuritySettings($conn);
    $lim = (int)$s['api_failed_auth_limit'];
    $d['guards'][] = $lim > 0 ? secoverT('g.api_ban', ['n' => $lim, 'mins' => (int)$s['api_failed_auth_minutes']]) : secoverT('g.api_ban_off');
    $d['guards'][] = secoverT('g.api_admin_' . (in_array(secoverSetting($conn, 'api_admin_keys', 'allow'), ['allow', 'require_ips', 'forbid'], true) ? secoverSetting($conn, 'api_admin_keys', 'allow') : 'allow'));
    if ($lim <= 0) $d['warn'][] = secoverT('w.api_ban_off');
    return $d;
}

function secoverMcp(PDO $conn): array
{
    require_once __DIR__ . '/mcp_oauth.php';
    $keys = secoverCount($conn, "SELECT COUNT(*) FROM api_keys WHERE active = 1 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) AND permissions LIKE '%\"mcp\"%'");
    $signin = mcpOAuthReady($conn) && mcpOAuthEnabled($conn);
    $d = ['key' => 'mcp', 'group' => 'apps', 'state' => ($keys || $signin) ? 'on' : 'off', 'settings' => 'system/api/?tab=signin', 'log' => 'system/api/?tab=activity'];
    $d['facts'][] = secoverT('f.mcp_keys', ['n' => (int)$keys]);
    if ($signin) {
        $d['facts'][] = secoverT('f.mcp_signin_on', ['n' => count(mcpOAuthConnections($conn, null))]);
        if (mcpOAuthSettings($conn)['mcp_oauth_app_policy'] !== 'approved') $d['facts'][] = secoverT('f.mcp_any_app');
        if (mcpOAuthSettings($conn)['mcp_oauth_allow_private'] === '1') $d['warn'][] = secoverT('w.mcp_private');
    } else {
        $d['facts'][] = secoverT('f.mcp_signin_off');
    }
    $d['guards'][] = secoverT('g.mcp_readonly');
    $d['guards'][] = secoverT('g.mcp_signin');
    $sensitive = secoverCount($conn, "SELECT COUNT(*) FROM api_keys WHERE active = 1 AND permissions LIKE '%\"mcp\"%' AND (permissions LIKE '%ticket_messages%' OR permissions LIKE '%people_details%')");
    if ($sensitive) $d['warn'][] = secoverItems($conn, 'wl.mcp_sensitive',
        "SELECT id, name FROM api_keys WHERE active = 1 AND permissions LIKE '%\"mcp\"%' AND (permissions LIKE '%ticket_messages%' OR permissions LIKE '%people_details%') ORDER BY name",
        [], fn($id) => 'system/api/');
    return $d;
}

function secoverAgents(PDO $conn): array
{
    $n = secoverCount($conn, 'SELECT COUNT(*) FROM apikeys WHERE active = 1');
    $d = ['key' => 'agents', 'group' => 'apps', 'state' => $n ? 'on' : 'off', 'settings' => 'software/settings/?tab=api-keys', 'log' => null];
    $d['facts'][] = secoverT('f.agent_keys', ['n' => (int)$n]);
    $d['guards'][] = secoverT('g.agent_hashed');
    $unhashed = secoverCount($conn, 'SELECT COUNT(*) FROM apikeys WHERE apikey_hash IS NULL AND CHAR_LENGTH(apikey) > 8');
    if ($unhashed) $d['warn'][] = secoverItems($conn, 'wl.agent_unhashed',
        'SELECT id, label AS name FROM apikeys WHERE apikey_hash IS NULL AND CHAR_LENGTH(apikey) > 8 ORDER BY label',
        [], fn($id) => 'software/settings/?tab=api-keys');
    return $d;
}

function secoverIntegrationsIn(PDO $conn): array
{
    $on = [];
    foreach (['threecx_token' => '3CX', 'zabbix_token' => 'Zabbix'] as $k => $name) {
        if ((string)secoverSetting($conn, $k, '') !== '') $on[] = $name;
    }
    $d = ['key' => 'integrations_in', 'group' => 'apps', 'state' => $on ? 'on' : 'off', 'settings' => 'system/integrations/', 'log' => null];
    $d['facts'][] = $on ? secoverT('f.integrations_on', ['names' => implode(', ', $on)]) : secoverT('f.integrations_off');
    $d['guards'][] = secoverT('g.integration_token');
    return $d;
}

function secoverExtension(PDO $conn): array
{
    $policy = secoverSetting($conn, 'extension_connect_policy', 'allowed');
    $n = secoverCount($conn, 'SELECT COUNT(*) FROM extension_keys WHERE active = 1');
    $d = ['key' => 'extension', 'group' => 'apps', 'state' => $policy === 'nobody' ? 'off' : 'on', 'settings' => 'system/browser-extension/', 'log' => null];
    $d['facts'][] = secoverT('f.extension', ['n' => (int)$n]);
    $d['guards'][] = secoverT('g.extension_' . (in_array($policy, ['anyone', 'allowed', 'nobody'], true) ? $policy : 'allowed'));
    $d['guards'][] = secoverT('g.extension_hashed');
    return $d;
}

/* ─── Links that work without signing in ──────────────────────────────────── */

function secoverCalendarFeeds(PDO $conn): array
{
    $cal = (int)secoverCount($conn, "SELECT COUNT(*) FROM user_preferences WHERE preference_key = 'calendar_feed_token' AND preference_value <> ''");
    $sched = (int)secoverCount($conn, "SELECT COUNT(*) FROM user_preferences WHERE preference_key = 'tickets_schedule_feed_token' AND preference_value <> ''");
    $mode = secoverSetting($conn, 'tickets_schedule_feed_mode', 'full');
    $d = ['key' => 'calendar_feeds', 'group' => 'links', 'state' => ($cal || $sched) ? 'on' : 'off', 'settings' => 'system/calendar-sync/#subscriptions', 'log' => null];
    $d['facts'][] = secoverT('f.feeds', ['cal' => $cal, 'sched' => $sched]);
    $d['guards'][] = secoverT('g.feed_secret');
    if ($mode === 'off') $d['guards'][] = secoverT('g.schedule_off');
    elseif ($mode === 'ref') $d['guards'][] = secoverT('g.schedule_ref');
    else $d['facts'][] = secoverT('f.schedule_full');
    return $d;
}

function secoverCsat(PDO $conn): array
{
    require_once __DIR__ . '/module_availability.php';
    $on = moduleIsEnabled($conn, 'csat');
    $days = (int)secoverSetting($conn, 'csat_link_days', '30');
    $d = ['key' => 'csat', 'group' => 'links', 'state' => $on ? 'on' : 'off', 'settings' => 'tickets/settings/?tab=csat', 'log' => 'tickets/csat/'];
    if ($on) {
        $open = secoverCount($conn, 'SELECT COUNT(*) FROM ticket_csat_responses WHERE responded_datetime IS NULL'
            . ($days > 0 ? ' AND sent_datetime > UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY' : ''));
        if ($open !== null) $d['facts'][] = secoverT('f.csat_open', ['n' => $open]);
        $d['guards'][] = secoverT('g.csat_link');
        $d['guards'][] = $days > 0 ? secoverT('g.csat_expiry', ['n' => $days]) : secoverT('g.csat_no_expiry');
        if ($days <= 0) $d['warn'][] = secoverT('w.csat_no_expiry');
    }
    return $d;
}

function secoverLmsTests(PDO $conn): array
{
    require_once __DIR__ . '/module_availability.php';
    $on = moduleIsEnabled($conn, 'lms');
    $live = $on ? secoverCount($conn, 'SELECT COUNT(*) FROM lms_ct_sittings WHERE is_cancelled = 0 AND submitted_datetime IS NULL AND (expires_datetime > UTC_TIMESTAMP() OR started_datetime IS NOT NULL)') : 0;
    $d = ['key' => 'lms_tests', 'group' => 'links', 'state' => ($on && $live) ? 'on' : 'off', 'settings' => 'lms/tests/', 'log' => 'lms/tests/'];
    $d['facts'][] = secoverT('f.lms_links', ['n' => (int)$live]);
    $d['guards'][] = secoverT('g.lms_link');
    return $d;
}

function secoverWebchat(PDO $conn): array
{
    $rows = [];
    try {
        $rows = $conn->query("SELECT w.id, c.name, w.allowed_origins, w.ai_enabled FROM webchat_widgets w JOIN messaging_channels c ON c.id = w.channel_id WHERE c.is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    $d = ['key' => 'webchat', 'group' => 'links', 'state' => $rows ? 'on' : 'off', 'settings' => 'tickets/settings/?tab=webchat', 'log' => null];
    $d['facts'][] = secoverT('f.webchat', ['n' => count($rows)]);
    if ($rows) {
        require_once __DIR__ . '/webchat/webchat.php';
        $openRows = array_values(array_filter($rows, fn($r) => !webchatParseOrigins($r['allowed_origins'] ?? null)));
        $open = count($openRows);
        $ai = count(array_filter($rows, fn($r) => (int)$r['ai_enabled'] === 1));
        $d['guards'][] = secoverT('g.webchat');
        if ($ai) $d['facts'][] = secoverT('f.webchat_ai', ['n' => $ai]);
        if ($open) $d['warn'][] = ['text' => secoverT('wl.webchat_any_site', ['n' => $open]),
            'items' => array_map(fn($r) => ['name' => (string)$r['name'], 'url' => 'tickets/settings/?tab=webchat'], array_slice($openRows, 0, 10)), 'more' => max(0, $open - 10)];
    }
    return $d;
}

/* ─── Things that call in ─────────────────────────────────────────────────── */

function secoverMessaging(PDO $conn): array
{
    $byType = [];
    try {
        $byType = $conn->query("SELECT channel_type, COUNT(*) FROM messaging_channels WHERE is_active = 1 AND channel_type <> 'webchat' GROUP BY channel_type")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {}
    $n = array_sum($byType);
    $d = ['key' => 'messaging', 'group' => 'callins', 'state' => $n ? 'on' : 'off', 'settings' => 'tickets/settings/?tab=messaging', 'log' => null];
    $d['facts'][] = $n ? secoverT('f.messaging', ['n' => $n, 'types' => implode(', ', array_map('ucfirst', array_keys($byType)))]) : secoverT('f.messaging_none');
    if ($n) {
        $d['guards'][] = secoverT('g.messaging_signed');
        $relayNoSecret = secoverCount($conn, "SELECT COUNT(*) FROM messaging_channels WHERE is_active = 1 AND ingress_mode = 'relay' AND COALESCE(relay_secret, '') = ''");
        if ($relayNoSecret) $d['warn'][] = secoverItems($conn, 'wl.relay_no_secret',
            "SELECT id, name FROM messaging_channels WHERE is_active = 1 AND ingress_mode = 'relay' AND COALESCE(relay_secret, '') = '' ORDER BY name",
            [], fn($id) => 'tickets/settings/?tab=messaging');
    }
    return $d;
}

function secoverGraph(PDO $conn): array
{
    $n = secoverCount($conn, "SELECT COUNT(*) FROM calendar_enrolments WHERE mode = 'push' AND subscription_id IS NOT NULL AND subscription_expires > UTC_TIMESTAMP()");
    $d = ['key' => 'graph', 'group' => 'callins', 'state' => $n ? 'on' : 'off', 'settings' => 'system/calendar-sync/#inbound', 'log' => null];
    $d['facts'][] = secoverT('f.graph', ['n' => (int)$n]);
    $d['guards'][] = secoverT('g.graph');
    return $d;
}

function secoverCron(PDO $conn): array
{
    $set = 0;
    foreach (['workflow_cron_token', 'sla_cron_token', 'integration_cron_token', 'webhook_cron_token', 'lms_reminder_cron_token', 'domain_cron_token'] as $k) {
        if ((string)secoverSetting($conn, $k, '') !== '') $set++;
    }
    $d = ['key' => 'cron', 'group' => 'callins', 'state' => $set ? 'on' : 'off', 'settings' => null, 'log' => 'reporting/logs/jobs/'];
    $d['facts'][] = secoverT('f.cron', ['n' => $set]);
    $d['guards'][] = secoverT('g.cron');
    return $d;
}

/* ─── Banned right now ────────────────────────────────────────────────────── */

/** Addresses blocked now: [ip, by (login|portal|api), until UTC]. */
function secoverBans(PDO $conn): array
{
    $out = [];
    try {
        foreach ($conn->query("SELECT scope, subject, blocked_until FROM rate_guard WHERE scope IN ('login', 'portal_login') AND blocked_until > UTC_TIMESTAMP() ORDER BY blocked_until DESC LIMIT 100") as $r) {
            $out[] = ['ip' => $r['subject'], 'by' => $r['scope'] === 'login' ? 'login' : 'portal', 'until' => $r['blocked_until']];
        }
    } catch (Throwable $e) {}
    try {
        require_once __DIR__ . '/api_security.php';
        $s = apiSecuritySettings($conn);
        $lim = (int)$s['api_failed_auth_limit']; $mins = max(1, (int)$s['api_failed_auth_minutes']);
        if ($lim > 0) {
            $st = $conn->prepare("SELECT ip_address, MAX(created_datetime) + INTERVAL $mins MINUTE AS until_dt FROM api_key_events
                                   WHERE event = 'auth_failed' AND ip_address IS NOT NULL AND created_datetime > UTC_TIMESTAMP() - INTERVAL $mins MINUTE
                                   GROUP BY ip_address HAVING COUNT(*) >= ? ORDER BY until_dt DESC LIMIT 100");
            $st->execute([$lim]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['ip' => $r['ip_address'], 'by' => 'api', 'until' => $r['until_dt']];
        }
    } catch (Throwable $e) {}
    return $out;
}
