<?php
/**
 * MCP sign-in with OAuth (MCP-OAuth-Design, stages 1 and 2 - 12 December 2026).
 *
 * FreeITSM is the authorization server for its own MCP endpoint. An AI app (Claude, ChatGPT,
 * Copilot...) is given the MCP address, is told where to sign in by the standard discovery
 * documents (api/oauth/), sends the person to oauth/authorize.php - FreeITSM's normal login,
 * SSO and MFA - and, once they press Allow, swaps a one-use code for tokens at api/oauth/token.php.
 * Every MCP call then carries the access token, which mcpOAuthAuthenticate() turns back into the
 * same thing an API key is: this analyst, these ticks, these companies.
 *
 * DECISIONS (wiki MCP-OAuth-Design, Ed 12 Dec 2026): off until an administrator switches it on;
 * only analysts given Cap::REPORTING_MCP_CONNECT may connect; any app that identifies itself
 * (the consent screen is the gate), or only approved apps by setting; read-only - the scopes
 * are the existing MCP key ticks; an email on each new connection, on by default.
 *
 * TRAPs:
 *   - every token, code and client id is stored as a SHA-256 hash; a raw value exists only in
 *     the response that hands it to the app;
 *   - a refresh token is single-use (rotation); one used twice was copied, and the whole
 *     connection is revoked (mcpOAuthRefresh());
 *   - every use re-checks that the analyst is still active and still holds the permission, so
 *     disabling someone in Entra (and so in FreeITSM) stops their apps at the next call;
 *   - fetching an app's metadata document is a request to an address someone else chose:
 *     mcpOAuthFetchClientDocument() is fenced (HTTPS only, no redirects, public addresses only,
 *     pinned to the address it checked, 5 seconds, 64 KB).
 *
 * @wiki MCP-OAuth-Design
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/rbac.php';

/** Scope => the MCP key tick it stands for. Read-only by decision: there are no write scopes. */
const MCP_OAUTH_SCOPES = [
    'mcp'                 => 'read',
    'mcp.ticket_text'     => 'ticket_text',
    'mcp.ticket_messages' => 'ticket_messages',
    'mcp.people'          => 'people_details',
];

/** Every setting, and its value until someone saves another. */
const MCP_OAUTH_DEFAULTS = [
    'mcp_oauth_enabled'       => '0',        // TRAP: off on upgrade - a new way in is switched on by a person
    'mcp_oauth_scopes'        => '["mcp"]',  // the scopes that may be granted at all (the cautious end, like a new key)
    'mcp_oauth_app_policy'    => 'any',      // any (the consent screen is the gate) | approved
    'mcp_oauth_access_ttl'    => '900',      // seconds - 15 minutes (RFC 9700: short-lived; the app renews it itself)
    'mcp_oauth_refresh_days'  => '30',
    'mcp_oauth_notify'        => '1',        // email the person on a new connection
    'mcp_oauth_allow_private' => '0',        // let an app's document be fetched from a private address (testing only)
];

/** Have Database Verification's tables arrived? */
function mcpOAuthReady(PDO $conn): bool
{
    static $ok = [];
    $k = spl_object_id($conn);
    if (!isset($ok[$k])) {
        try { $conn->query('SELECT 1 FROM oauth_tokens LIMIT 0'); $conn->query('SELECT 1 FROM oauth_clients LIMIT 0'); $ok[$k] = true; }
        catch (Throwable $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

/** The settings, laid over their defaults. */
function mcpOAuthSettings(PDO $conn): array
{
    $out = MCP_OAUTH_DEFAULTS;
    try {
        $in = implode(',', array_fill(0, count($out), '?'));
        $s = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($in)");
        $s->execute(array_keys($out));
        foreach ($s->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $v) if ($v !== null) $out[$key] = (string)$v;
    } catch (Throwable $e) { /* defaults */ }
    return $out;
}

/** Is sign-in switched on, set up, and on an address it may run on? */
function mcpOAuthEnabled(PDO $conn): bool
{
    return mcpOAuthReady($conn) && mcpOAuthSettings($conn)['mcp_oauth_enabled'] === '1' && mcpOAuthHttpsOk();
}

/** The scopes an administrator allows to be granted (always including the base 'mcp'). */
function mcpOAuthAllowedScopes(PDO $conn): array
{
    $a = json_decode(mcpOAuthSettings($conn)['mcp_oauth_scopes'], true);
    $a = is_array($a) ? array_values(array_intersect($a, array_keys(MCP_OAUTH_SCOPES))) : [];
    return array_values(array_unique(array_merge(['mcp'], $a)));
}

/**
 * Save the settings (System -> API -> MCP sign-in). Every value is checked; the change is logged.
 * Switching on is refused unless the install's address is HTTPS (or localhost, for testing).
 */
function mcpOAuthSaveSettings(PDO $conn, array $in, int $analystId): void
{
    $old = mcpOAuthSettings($conn);
    $clean = [];
    foreach ($in as $k => $v) {
        switch ($k) {
            case 'mcp_oauth_enabled': case 'mcp_oauth_notify': case 'mcp_oauth_allow_private':
                $clean[$k] = !empty($v) && $v !== '0' ? '1' : '0'; break;
            case 'mcp_oauth_app_policy': $clean[$k] = $v === 'approved' ? 'approved' : 'any'; break;
            case 'mcp_oauth_access_ttl': $clean[$k] = (string)max(300, min(86400, (int)$v)); break;
            case 'mcp_oauth_refresh_days': $clean[$k] = (string)max(1, min(365, (int)$v)); break;
            case 'mcp_oauth_scopes':
                $a = is_array($v) ? $v : (json_decode((string)$v, true) ?: []);
                $clean[$k] = json_encode(array_values(array_unique(array_merge(['mcp'], array_intersect($a, array_keys(MCP_OAUTH_SCOPES))))));
                break;
        }
    }
    if (($clean['mcp_oauth_enabled'] ?? '0') === '1' && mcpOAuthBase() === '') {
        throw new InvalidArgumentException('MCP sign-in needs FreeITSM to know its own web address. Set it in Tickets -> Settings -> Public web address, then switch this on.');
    }
    if (($clean['mcp_oauth_enabled'] ?? '0') === '1' && !mcpOAuthHttpsOk()) {
        throw new InvalidArgumentException('MCP sign-in needs this install to be reached over HTTPS (localhost is allowed for testing).');
    }
    $up = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $changed = [];
    foreach ($clean as $k => $v) {
        $up->execute([$k, $v]);
        if (($old[$k] ?? null) !== $v) $changed[$k] = ['from' => $old[$k] ?? null, 'to' => $v];
    }
    if ($changed) mcpOAuthLog($conn, $analystId, 'settings', $changed);
}

/** A line in the system log (System -> Logs), type 'mcp_oauth'. Never fails the caller. */
function mcpOAuthLog(PDO $conn, ?int $analystId, string $event, array $details = []): void
{
    try {
        $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('mcp_oauth', ?, ?, UTC_TIMESTAMP())")
             ->execute([$analystId ?: null, json_encode(['event' => $event] + $details + ['ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45)])]);
    } catch (Throwable $e) { error_log('mcp oauth log: ' . $e->getMessage()); }
}

// ─── Addresses ─────────────────────────────────────────────────────────────

/**
 * The install's public address, ending in '/' - or '' when FreeITSM does not know an
 * address it can trust.
 *
 * TRAP: never built from the request's Host header alone. The discovery documents tell an
 * AI app where to send people to sign in and where to send their codes, and the "an AI app
 * was connected" email links to it - so whoever sent the request chose those addresses.
 * publicTrustedBaseUrl() answers with the configured public web address, or one an
 * administrator has signed in on, or nothing; with nothing, MCP sign-in is simply off
 * (mcpOAuthEnabled()) until the address is set.
 */
function mcpOAuthBase(): string
{
    try {
        require_once __DIR__ . '/public_url.php';
        $base = publicTrustedBaseUrl(connectToDatabase());
    } catch (Throwable $e) { $base = ''; }
    return $base === '' ? '' : rtrim($base, '/') . '/';
}
function mcpOAuthIssuer(): string   { return mcpOAuthBase() . 'api/oauth'; }
function mcpOAuthResource(): string { return mcpOAuthBase() . 'api/mcp/'; }
/** Is the address HTTPS - or localhost, for testing? The spec requires every sign-in endpoint over HTTPS. */
function mcpOAuthHttpsOk(): bool
{
    if (mcpOAuthBase() === '') return false;   // no trusted address: not on any address it may run on
    $u = parse_url(mcpOAuthBase());
    if (($u['scheme'] ?? '') === 'https') return true;
    return in_array(strtolower($u['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]', '::1'], true);
}
/** The same resource, written with or without a trailing slash. */
function mcpOAuthSameResource(string $a, string $b): bool { return rtrim($a, '/') === rtrim($b, '/'); }

// ─── Scopes ────────────────────────────────────────────────────────────────

/**
 * What a request may have: the scopes it asked for that are allowed, always with the base 'mcp'.
 * 'mcp.ticket_messages' brings 'mcp.ticket_text' with it (the key ticks nest the same way).
 */
function mcpOAuthGrantableScopes(PDO $conn, string $asked): array
{
    $want = array_filter(preg_split('/\s+/', trim($asked)) ?: []);
    $ok = array_values(array_intersect($want, mcpOAuthAllowedScopes($conn)));
    if (in_array('mcp.ticket_messages', $ok, true) && !in_array('mcp.ticket_text', $ok, true) && in_array('mcp.ticket_text', mcpOAuthAllowedScopes($conn), true)) $ok[] = 'mcp.ticket_text';
    return array_values(array_unique(array_merge(['mcp'], $ok)));
}
/** The MCP key ticks a list of scopes stands for. */
function mcpOAuthTicks(array $scopes): array
{
    $t = [];
    foreach ($scopes as $s) if (isset(MCP_OAUTH_SCOPES[$s])) $t[] = MCP_OAUTH_SCOPES[$s];
    return array_values(array_unique($t));
}

// ─── Apps ──────────────────────────────────────────────────────────────────

/** A random value for the wire: url-safe, $bytes of randomness. */
function mcpOAuthRandom(int $bytes = 32): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }

/**
 * An app by client_id - one an administrator added, or (stage 2) one that identifies itself. Null if neither.
 * TRAP: $fetch = false at the token endpoint. Anyone can call it without signing in, so it must never make
 * FreeITSM fetch an address or save an app - an app is first read on the consent page, after the person
 * has signed in, and only a code from there can be swapped.
 */
function mcpOAuthClient(PDO $conn, string $clientId, bool $fetch = true): ?array
{
    if ($clientId === '' || strlen($clientId) > 500) return null;
    $s = $conn->prepare('SELECT * FROM oauth_clients WHERE client_id_hash = ?');
    $s->execute([hash('sha256', $clientId)]);
    $row = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    $isUrl = str_starts_with($clientId, 'https://');
    // A self-identifying app's document is read again once a day.
    if ($fetch && $isUrl && (!$row || $row['source'] === 'cimd') && (!$row || strtotime((string)$row['fetched_datetime'] . ' UTC') < time() - 86400)) {
        try {
            $doc = mcpOAuthFetchClientDocument($conn, $clientId);
            $name = mb_substr($doc['name'], 0, 200);
            $uris = json_encode($doc['redirect_uris']);
            if ($row) {
                $conn->prepare("UPDATE oauth_clients SET name = ?, redirect_uris = ?, fetched_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$name, $uris, (int)$row['id']]);
            } else {
                $conn->prepare("INSERT INTO oauth_clients (client_id, client_id_hash, name, redirect_uris, source, is_approved, fetched_datetime) VALUES (?, ?, ?, ?, 'cimd', 0, UTC_TIMESTAMP())")
                     ->execute([$clientId, hash('sha256', $clientId), $name, $uris]);
            }
            $s->execute([hash('sha256', $clientId)]);
            $row = $s->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            mcpOAuthLog($conn, null, 'client_document_refused', ['client_id' => mb_substr($clientId, 0, 300), 'why' => $e->getMessage()]);
            if (!$row) return null;   // a cached copy is still good for the day; no copy, no app
        }
    }
    if (!$row) return null;
    $row['redirect_uris'] = json_decode((string)$row['redirect_uris'], true) ?: [];
    return $row;
}

/** May this app be used now, under the app policy? */
function mcpOAuthClientAllowed(PDO $conn, array $client): bool
{
    // Blocked beats every policy - and survives the app identifying itself again (deleting does not).
    if ((int)($client['is_blocked'] ?? 0) === 1) return false;
    return mcpOAuthSettings($conn)['mcp_oauth_app_policy'] !== 'approved' || (int)$client['is_approved'] === 1;
}

/**
 * Read an app's Client ID Metadata Document - a request to an address someone else chose, so fenced:
 * HTTPS only, a path, no redirects, every resolved address public (unless the setting allows private
 * ones for testing), the connection pinned to the address that was checked (no DNS rebinding),
 * 5 seconds, 64 KB. The document's client_id must equal the address exactly.
 *
 * @return array{name:string, redirect_uris:list<string>}
 * @throws RuntimeException with the reason
 */
function mcpOAuthFetchClientDocument(PDO $conn, string $url): array
{
    $u = parse_url($url);
    if (($u['scheme'] ?? '') !== 'https' || empty($u['host']) || empty($u['path']) || $u['path'] === '/' || isset($u['user']) || isset($u['pass']) || isset($u['fragment'])) {
        throw new RuntimeException('The app\'s address is not an HTTPS address with a path.');
    }
    $host = strtolower($u['host']);
    $port = (int)($u['port'] ?? 443);
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) throw new RuntimeException('The app\'s address does not resolve.');
    $private = mcpOAuthSettings($conn)['mcp_oauth_allow_private'] === '1';
    foreach ($ips as $ip) {
        if (!$private && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new RuntimeException('The app\'s address is a private or reserved one.');
        }
    }
    $body = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_RESOLVE => ["$host:$port:{$ips[0]}"],
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'FreeITSM-MCP-signin',
        CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body) {
            $body .= $chunk;
            return strlen($body) > 65536 ? 0 : strlen($chunk);   // 0 stops the transfer
        },
    ]);
    // TRAP: PHP on Windows (WAMP) has no CA bundle of its own - without this every app's
    // document fails with "unable to get local issuer certificate" (Claude, 12 Dec 2026).
    // The same resolver as every other outbound call: php.ini, then includes/cacert.pem.
    require_once __DIR__ . '/ssl.php';
    $ca = defined('SSL_CA_BUNDLE') ? SSL_CA_BUNDLE : sslResolveCaBundle();
    if ($ca !== '') curl_setopt($ch, CURLOPT_CAINFO, $ca);
    // HTTPS only, even if something tried to redirect elsewhere (redirects are off anyway).
    if (defined('CURLOPT_PROTOCOLS_STR')) curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'https'); else curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (strlen($body) > 65536) throw new RuntimeException('The app\'s document is larger than 64 KB.');
    if ($ok === false || $status !== 200) throw new RuntimeException('The app\'s document could not be read (' . ($err !== '' ? $err : "HTTP $status") . ').');
    $doc = json_decode($body, true);
    if (!is_array($doc)) throw new RuntimeException('The app\'s document is not JSON.');
    if (($doc['client_id'] ?? null) !== $url) throw new RuntimeException('The app\'s document names a different client_id.');
    // The same rule as an app added by hand: an address that fails it is dropped, never used.
    $uris = array_values(array_filter((array)($doc['redirect_uris'] ?? []), fn($r) => is_string($r) && strlen($r) <= 1000 && mcpOAuthRedirectOk($r)));
    if (!$uris) throw new RuntimeException('The app\'s document lists no return address FreeITSM accepts.');
    $name = trim((string)($doc['client_name'] ?? '')) ?: $host;
    return ['name' => $name, 'redirect_uris' => $uris];
}

/**
 * May an app send people back to this address? HTTPS, a loopback address (desktop apps), or an app's
 * own scheme (claude://...) - never javascript:, data:, file: or plain http elsewhere, never a fragment.
 * Used for apps added by hand AND for the addresses an app declares about itself.
 */
function mcpOAuthRedirectOk(string $r): bool
{
    $p = parse_url(trim($r));
    if ($p === false || $r === '') return false;
    $scheme = strtolower($p['scheme'] ?? '');
    $loop = $scheme === 'http' && in_array(strtolower($p['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]'], true);
    return ($scheme === 'https' || $loop || ($scheme !== '' && !in_array($scheme, ['http', 'javascript', 'data', 'file', 'vbscript'], true))) && !isset($p['fragment']);
}

/** Add an app by hand (System -> API): a name and its return addresses. Returns its new client_id. */
function mcpOAuthAddClient(PDO $conn, string $name, array $redirectUris, int $analystId): string
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 200) throw new InvalidArgumentException('Give the app a name.');
    $uris = [];
    foreach ($redirectUris as $r) {
        $r = trim((string)$r);
        if ($r === '') continue;
        if (!mcpOAuthRedirectOk($r)) throw new InvalidArgumentException("Not a return address an app may use: $r");
        $uris[] = $r;
    }
    if (!$uris) throw new InvalidArgumentException('Give at least one return address.');
    $clientId = 'freeitsm-' . mcpOAuthRandom(12);
    $conn->prepare("INSERT INTO oauth_clients (client_id, client_id_hash, name, redirect_uris, source, is_approved, created_by) VALUES (?, ?, ?, ?, 'manual', 1, ?)")
         ->execute([$clientId, hash('sha256', $clientId), $name, json_encode($uris), $analystId]);
    mcpOAuthLog($conn, $analystId, 'app_added', ['name' => $name]);
    return $clientId;
}

/** Approve, unapprove, block, unblock or delete an app (System -> API). Blocking and deleting end its connections. */
function mcpOAuthSetClient(PDO $conn, int $id, string $action, int $analystId): void
{
    $s = $conn->prepare('SELECT * FROM oauth_clients WHERE id = ?');
    $s->execute([$id]);
    $c = $s->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new InvalidArgumentException('That app was not found.');
    if ($action === 'approve' || $action === 'unapprove') {
        $conn->prepare('UPDATE oauth_clients SET is_approved = ? WHERE id = ?')->execute([$action === 'approve' ? 1 : 0, $id]);
    } elseif ($action === 'block' || $action === 'unblock') {
        $conn->prepare('UPDATE oauth_clients SET is_blocked = ? WHERE id = ?')->execute([$action === 'block' ? 1 : 0, $id]);
        if ($action === 'block') {
            $conn->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE client_id_hash = ?')->execute([$c['client_id_hash']]);
            $conn->prepare('DELETE FROM oauth_codes WHERE client_id_hash = ?')->execute([$c['client_id_hash']]);
        }
    } elseif ($action === 'delete') {
        $conn->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE client_id_hash = ?')->execute([$c['client_id_hash']]);
        $conn->prepare('DELETE FROM oauth_codes WHERE client_id_hash = ?')->execute([$c['client_id_hash']]);
        $conn->prepare('DELETE FROM oauth_clients WHERE id = ?')->execute([$id]);
    } else {
        throw new InvalidArgumentException('Unknown change.');
    }
    mcpOAuthLog($conn, $analystId, 'app_' . $action, ['name' => $c['name']]);
}

/** Every app (System -> API), with how many live connections each has. */
function mcpOAuthClients(PDO $conn): array
{
    $rows = $conn->query("SELECT c.id, c.client_id, c.name, c.redirect_uris, c.source, c.is_approved, c.is_blocked, c.created_datetime,
                                 (SELECT COUNT(DISTINCT t.grant_id) FROM oauth_tokens t WHERE t.client_id_hash = c.client_id_hash AND t.revoked = 0 AND t.replaced = 0
                                     AND (t.access_expires > UTC_TIMESTAMP() OR t.refresh_expires > UTC_TIMESTAMP())) AS connections
                            FROM oauth_clients c ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'client_id' => $r['client_id'], 'name' => $r['name'],
        'redirect_uris' => json_decode((string)$r['redirect_uris'], true) ?: [], 'source' => $r['source'], 'approved' => (bool)$r['is_approved'], 'blocked' => (bool)$r['is_blocked'],
        'created' => $r['created_datetime'], 'connections' => (int)$r['connections']], $rows);
}

// ─── Who may connect ───────────────────────────────────────────────────────

/** May this analyst connect an AI app (active, and holding the permission)? */
function mcpOAuthAnalystMay(PDO $conn, int $analystId): bool
{
    $s = $conn->prepare('SELECT is_active FROM analysts WHERE id = ?');
    $s->execute([$analystId]);
    if ((int)$s->fetchColumn() !== 1) return false;
    return analystHasCapability($conn, $analystId, Cap::REPORTING_MCP_CONNECT);
}

// ─── The authorization request ─────────────────────────────────────────────

/**
 * Check an authorization request (oauth/authorize.php). Returns what the consent screen needs.
 * Throws InvalidArgumentException; when its code is 1 the error may be sent back to the app's
 * return address (it is a known one), otherwise it is shown here and NEVER redirected - an
 * unchecked return address is how a sign-in server becomes an open redirect.
 */
function mcpOAuthCheckRequest(PDO $conn, array $q): array
{
    $client = mcpOAuthClient($conn, (string)($q['client_id'] ?? ''));
    if (!$client) throw new InvalidArgumentException('This app is not known to FreeITSM, and does not identify itself in a way FreeITSM can check.', 0);
    $redirect = (string)($q['redirect_uri'] ?? '');
    if ($redirect === '' && count($client['redirect_uris']) === 1) $redirect = $client['redirect_uris'][0];
    if (!in_array($redirect, $client['redirect_uris'], true)) throw new InvalidArgumentException('The app asked to send you back to an address it has not declared.', 0);
    $out = ['client' => $client, 'redirect_uri' => $redirect, 'state' => (string)($q['state'] ?? '')];
    if (!mcpOAuthClientAllowed($conn, $client)) throw new InvalidArgumentException((int)($client['is_blocked'] ?? 0) === 1
        ? 'unauthorized_client|Your administrator has blocked this app.' : 'unauthorized_client|This app has not been approved by your administrator.', 1);
    if (($q['response_type'] ?? '') !== 'code') throw new InvalidArgumentException('unsupported_response_type|Only response_type=code is supported.', 1);
    $challenge = (string)($q['code_challenge'] ?? '');
    if (($q['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
        throw new InvalidArgumentException('invalid_request|PKCE with code_challenge_method=S256 is required.', 1);
    }
    $resource = (string)($q['resource'] ?? '');
    if ($resource !== '' && !mcpOAuthSameResource($resource, mcpOAuthResource())) {
        throw new InvalidArgumentException('invalid_target|This server only issues tokens for its own MCP endpoint.', 1);
    }
    return $out + ['code_challenge' => $challenge, 'scopes' => mcpOAuthGrantableScopes($conn, (string)($q['scope'] ?? 'mcp')),
                   'resource' => $resource !== '' ? $resource : mcpOAuthResource()];
}

/** The person pressed Allow: a one-use code (60 seconds) for the app. Returns the raw code. */
function mcpOAuthIssueCode(PDO $conn, array $req, int $analystId): string
{
    $code = mcpOAuthRandom(32);
    $conn->prepare("INSERT INTO oauth_codes (code_hash, client_id_hash, analyst_id, redirect_uri, code_challenge, scopes, resource, expires_datetime)
                    VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL 60 SECOND)")
         ->execute([hash('sha256', $code), $req['client']['client_id_hash'], $analystId, $req['redirect_uri'], $req['code_challenge'], implode(' ', $req['scopes']), $req['resource']]);
    return $code;
}

/** The return address with the response's parameters added - iss on every response (RFC 9207). */
function mcpOAuthRedirectUrl(string $redirect, array $params): string
{
    $params['iss'] = mcpOAuthIssuer();
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return $redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($params);
}

// ─── Tokens ────────────────────────────────────────────────────────────────

/** An OAuth error for the token endpoint: [HTTP status, body]. */
function mcpOAuthError(string $error, string $description, int $status = 400, bool $guess = false): array
{
    // $guess: the request could only come from someone guessing (an unknown code, token or app, a wrong
    // PKCE verifier) - those count towards the address ban. An expired or ended connection does not:
    // apps meet those in normal use, and many people's apps share one provider's addresses.
    return [$status, ['error' => $error, 'error_description' => $description], $guess];
}

/** Mint an access token and a refresh token for a connection. Returns the token response body. */
function mcpOAuthMint(PDO $conn, string $grantId, string $clientIdHash, int $analystId, array $scopes, string $resource): array
{
    $set = mcpOAuthSettings($conn);
    $access = 'fitsmo_' . mcpOAuthRandom(32);
    $refresh = 'fitsmr_' . mcpOAuthRandom(32);
    $ttl = (int)$set['mcp_oauth_access_ttl'];
    $conn->prepare("INSERT INTO oauth_tokens (grant_id, client_id_hash, analyst_id, scopes, resource, access_hash, access_expires, refresh_hash, refresh_expires)
                    VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? SECOND, ?, UTC_TIMESTAMP() + INTERVAL ? DAY)")
         ->execute([$grantId, $clientIdHash, $analystId, implode(' ', $scopes), $resource, hash('sha256', $access), $ttl, hash('sha256', $refresh), (int)$set['mcp_oauth_refresh_days']]);
    return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'refresh_token' => $refresh, 'scope' => implode(' ', $scopes)];
}

/**
 * The token endpoint (api/oauth/token.php). $p: the form fields. Returns [HTTP status, body].
 * Public clients only (PKCE, no client secret) - token_endpoint_auth_methods_supported: none.
 */
function mcpOAuthToken(PDO $conn, array $p): array
{
    if (!mcpOAuthEnabled($conn)) return mcpOAuthError('invalid_request', 'MCP sign-in is switched off on this install.');
    // The address ban API keys already have (System -> API -> Threat protection): too many failed
    // attempts from one address and it is refused for a while - the API, MCP and sign-in alike.
    if (mcpOAuthAddressBlocked($conn)) return mcpOAuthError('slow_down', 'Too many failed attempts from this address. Try again later.', 429);
    $client = mcpOAuthClient($conn, (string)($p['client_id'] ?? ''), false);
    $grant = (string)($p['grant_type'] ?? '');
    if (!$client) $r = mcpOAuthError('invalid_client', 'Unknown app.', 401, true);
    elseif (!mcpOAuthClientAllowed($conn, $client)) $r = mcpOAuthError('unauthorized_client', 'This app may not connect.');
    elseif ($grant === 'authorization_code') $r = mcpOAuthExchangeCode($conn, $client, $p);
    elseif ($grant === 'refresh_token') $r = mcpOAuthRefresh($conn, $client, $p);
    else $r = mcpOAuthError('unsupported_grant_type', 'Use authorization_code or refresh_token.');
    if ($r[0] !== 200) mcpOAuthFailed($conn, $client, $grant, $r[1]['error'] ?? '?', $r[1]['error_description'] ?? '', !empty($r[2]));
    unset($r[2]);
    return $r;
}

/** Is this address banned for too many failed attempts? The API keys' counter and settings (includes/api_security.php). */
function mcpOAuthAddressBlocked(PDO $conn): bool
{
    require_once __DIR__ . '/api_security.php';
    if (!apiSecurityReady($conn)) return false;
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $s = apiSecuritySettings($conn);
    $limit = (int)$s['api_failed_auth_limit']; $mins = max(1, (int)$s['api_failed_auth_minutes']);
    if ($ip === '' || $limit <= 0) return false;
    try {
        $st = $conn->prepare("SELECT COUNT(*) FROM api_key_events WHERE event = 'auth_failed' AND ip_address = ? AND created_datetime > UTC_TIMESTAMP() - INTERVAL $mins MINUTE");
        $st->execute([$ip]);
        return (int)$st->fetchColumn() >= $limit;
    } catch (Throwable $e) { return false; }   // never block on a broken log
}

/**
 * A failed token request: in the sign-in log (who, which app, why, the address) and counted against
 * the address like a bad API key - which bans it at the limit and tells administrators. Never the
 * code, verifier or token.
 */
function mcpOAuthFailed(PDO $conn, ?array $client, string $grant, string $error, string $why, bool $guess): void
{
    mcpOAuthLog($conn, null, 'token_refused', ['app' => $client['name'] ?? null, 'grant' => mb_substr($grant, 0, 40), 'error' => $error, 'why' => $why]);
    if (!$guess) return;
    require_once __DIR__ . '/api_security.php';
    apiAuthFailed($conn, 'A failed MCP sign-in token request (' . $error . ').');
}

/** authorization_code: the one-use code, its return address, the PKCE verifier and the resource. */
function mcpOAuthExchangeCode(PDO $conn, array $client, array $p): array
{
    $s = $conn->prepare('SELECT * FROM oauth_codes WHERE code_hash = ?');
    $s->execute([hash('sha256', (string)($p['code'] ?? ''))]);
    $c = $s->fetch(PDO::FETCH_ASSOC);
    if (!$c || !hash_equals($c['client_id_hash'], $client['client_id_hash'])) return mcpOAuthError('invalid_grant', 'The code is unknown, used or expired.', 400, true);
    if ((int)$c['used'] === 1 || strtotime($c['expires_datetime'] . ' UTC') < time()) return mcpOAuthError('invalid_grant', 'The code is unknown, used or expired.');
    // TRAP: claimed in one statement - two requests with the same code cannot both win.
    $claim = $conn->prepare('UPDATE oauth_codes SET used = 1 WHERE id = ? AND used = 0');
    $claim->execute([(int)$c['id']]);
    if ($claim->rowCount() === 0) return mcpOAuthError('invalid_grant', 'The code has already been used.', 400, true);
    if ((string)($p['redirect_uri'] ?? $c['redirect_uri']) !== $c['redirect_uri']) return mcpOAuthError('invalid_grant', 'The return address does not match.', 400, true);
    $verifier = (string)($p['code_verifier'] ?? '');
    $calc = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    if ($verifier === '' || !hash_equals($c['code_challenge'], $calc)) return mcpOAuthError('invalid_grant', 'The PKCE verifier does not match.', 400, true);
    if (isset($p['resource']) && $p['resource'] !== '' && !mcpOAuthSameResource((string)$p['resource'], $c['resource'])) return mcpOAuthError('invalid_target', 'A different resource than the one signed in for.');
    if (!mcpOAuthAnalystMay($conn, (int)$c['analyst_id'])) return mcpOAuthError('invalid_grant', 'This person may no longer connect AI apps.');
    $grantId = bin2hex(random_bytes(16));
    $body = mcpOAuthMint($conn, $grantId, $client['client_id_hash'], (int)$c['analyst_id'], explode(' ', $c['scopes']), $c['resource']);
    mcpOAuthLog($conn, (int)$c['analyst_id'], 'connected', ['app' => $client['name'], 'scopes' => $c['scopes']]);
    mcpOAuthNotifyConnected($conn, (int)$c['analyst_id'], $client['name'], explode(' ', $c['scopes']));
    return [200, $body];
}

/**
 * refresh_token: single use. The row is marked replaced and a new pair minted on the same
 * connection. TRAP: a refresh token that was already replaced (or revoked) being used again means
 * it was copied - the whole connection is revoked and the person is told in the system log.
 */
function mcpOAuthRefresh(PDO $conn, array $client, array $p): array
{
    $s = $conn->prepare('SELECT * FROM oauth_tokens WHERE refresh_hash = ?');
    $s->execute([hash('sha256', (string)($p['refresh_token'] ?? ''))]);
    $t = $s->fetch(PDO::FETCH_ASSOC);
    if (!$t || !hash_equals($t['client_id_hash'], $client['client_id_hash'])) return mcpOAuthError('invalid_grant', 'Unknown refresh token.', 400, true);
    if ((int)$t['replaced'] === 1 || (int)$t['revoked'] === 1) {
        $conn->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE grant_id = ?')->execute([$t['grant_id']]);
        mcpOAuthLog($conn, (int)$t['analyst_id'], 'refresh_reused_connection_revoked', ['app' => $client['name']]);
        return mcpOAuthError('invalid_grant', 'This refresh token was already used; the connection has been ended. Connect again.', 400, (int)$t['replaced'] === 1);
    }
    if ($t['refresh_expires'] === null || strtotime($t['refresh_expires'] . ' UTC') < time()) return mcpOAuthError('invalid_grant', 'The refresh token has expired. Connect again.');
    $pw = $conn->prepare('SELECT password_changed_datetime FROM analysts WHERE id = ?');
    $pw->execute([(int)$t['analyst_id']]);
    if (mcpOAuthBeforePasswordChange($t + ['password_changed_datetime' => $pw->fetchColumn() ?: null])) {
        $conn->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE grant_id = ?')->execute([$t['grant_id']]);
        mcpOAuthLog($conn, (int)$t['analyst_id'], 'connection_ended_password_changed', ['app' => $client['name']]);
        return mcpOAuthError('invalid_grant', 'The password was changed; connect again.');
    }
    $claim = $conn->prepare('UPDATE oauth_tokens SET replaced = 1 WHERE id = ? AND replaced = 0 AND revoked = 0');
    $claim->execute([(int)$t['id']]);
    if ($claim->rowCount() === 0) return mcpOAuthError('invalid_grant', 'The refresh token was used at the same moment by another request.');
    if (!mcpOAuthAnalystMay($conn, (int)$t['analyst_id'])) {
        $conn->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE grant_id = ?')->execute([$t['grant_id']]);
        return mcpOAuthError('invalid_grant', 'This person may no longer connect AI apps.');
    }
    // The app may ask for less, never more.
    $scopes = explode(' ', $t['scopes']);
    if (!empty($p['scope'])) $scopes = array_values(array_intersect(preg_split('/\s+/', trim((string)$p['scope'])) ?: [], $scopes)) ?: ['mcp'];
    return [200, mcpOAuthMint($conn, $t['grant_id'], $t['client_id_hash'], (int)$t['analyst_id'], $scopes, $t['resource'])];
}

/** Was this access token ever issued here (expired or ended counts)? Unknown = a guess, for the address ban. */
function mcpOAuthTokenKnown(PDO $conn, string $raw): bool
{
    $s = $conn->prepare('SELECT 1 FROM oauth_tokens WHERE access_hash = ? LIMIT 1');
    $s->execute([hash('sha256', $raw)]);
    return (bool)$s->fetchColumn();
}

/**
 * Was this token made before the person's password last changed? Then it is dead - changing or
 * resetting a password ends AI connections the way it ends "keep me signed in" (includes/keep_signed_in.php).
 * TRAP: compared per token row, not per connection. Every row a refresh makes after the change can
 * only come from a row made before it - which is refused here - so the whole connection dies.
 */
function mcpOAuthBeforePasswordChange(array $t): bool
{
    if (empty($t['password_changed_datetime'])) return false;
    return strtotime($t['password_changed_datetime'] . ' UTC') > strtotime($t['created_datetime'] . ' UTC');
}

/** Revoke a token (RFC 7009 - api/oauth/revoke.php): the connection it belongs to ends. Always "OK". */
function mcpOAuthRevokeToken(PDO $conn, string $token): void
{
    $h = hash('sha256', $token);
    $s = $conn->prepare('SELECT grant_id, analyst_id FROM oauth_tokens WHERE access_hash = ? OR refresh_hash = ?');
    $s->execute([$h, $h]);
    if ($t = $s->fetch(PDO::FETCH_ASSOC)) {
        $conn->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE grant_id = ?')->execute([$t['grant_id']]);
        mcpOAuthLog($conn, (int)$t['analyst_id'], 'revoked_by_app');
    }
}

/**
 * Turn an access token from an MCP call back into what an API key is: this analyst, these
 * ticks, these companies. Null when the token is unknown, expired, revoked, for another
 * resource, or its person may no longer connect.
 */
function mcpOAuthAuthenticate(PDO $conn, string $raw): ?array
{
    if (!mcpOAuthEnabled($conn) || !str_starts_with($raw, 'fitsmo_')) return null;
    $s = $conn->prepare("SELECT t.*, a.full_name AS analyst_name, a.password_changed_datetime, c.name AS client_name
                           FROM oauth_tokens t JOIN analysts a ON a.id = t.analyst_id
                      LEFT JOIN oauth_clients c ON c.client_id_hash = t.client_id_hash
                          WHERE t.access_hash = ? AND t.revoked = 0 AND t.access_expires > UTC_TIMESTAMP()");
    $s->execute([hash('sha256', $raw)]);
    $t = $s->fetch(PDO::FETCH_ASSOC);
    if (!$t || !mcpOAuthSameResource($t['resource'], mcpOAuthResource())) return null;
    if (mcpOAuthBeforePasswordChange($t)) return null;
    if (!mcpOAuthAnalystMay($conn, (int)$t['analyst_id'])) return null;
    try { $conn->prepare('UPDATE oauth_tokens SET last_used_datetime = UTC_TIMESTAMP() WHERE id = ?')->execute([(int)$t['id']]); } catch (Throwable $e) {}
    require_once dirname(__DIR__) . '/api/v1/lib/auth.php';
    return [
        'id' => null, 'analyst_id' => (int)$t['analyst_id'], 'analyst_name' => $t['analyst_name'],
        'permissions' => ['mcp' => mcpOAuthTicks(explode(' ', $t['scopes']))],
        // Never wider than the analyst - the same narrowing an API key gets.
        'company_scope' => apiEffectiveCompanyScope($conn, (int)$t['analyst_id'], null),
        'oauth_grant' => $t['grant_id'], 'oauth_client' => $t['client_name'],
    ];
}

// ─── Connections ───────────────────────────────────────────────────────────

/** Live connections - one analyst's (Preferences -> Connected apps), or everyone's (null; System -> API). */
function mcpOAuthConnections(PDO $conn, ?int $analystId): array
{
    $sql = "SELECT t.grant_id, MAX(c.name) AS app, MAX(a.full_name) AS analyst, t.analyst_id, MIN(t.created_datetime) AS connected,
                   MAX(t.last_used_datetime) AS last_used, MAX(t.scopes) AS scopes
              FROM oauth_tokens t LEFT JOIN oauth_clients c ON c.client_id_hash = t.client_id_hash JOIN analysts a ON a.id = t.analyst_id
             WHERE t.revoked = 0 " . ($analystId !== null ? 'AND t.analyst_id = ?' : '') . "
          GROUP BY t.grant_id, t.analyst_id
            HAVING SUM(t.replaced = 0 AND (t.access_expires > UTC_TIMESTAMP() OR t.refresh_expires > UTC_TIMESTAMP())) > 0
          ORDER BY connected DESC";
    $s = $conn->prepare($sql);
    $s->execute($analystId !== null ? [$analystId] : []);
    return array_map(fn($r) => ['id' => $r['grant_id'], 'app' => $r['app'] ?? '?', 'analyst' => $r['analyst'], 'analyst_id' => (int)$r['analyst_id'],
        'connected' => $r['connected'], 'last_used' => $r['last_used'], 'scopes' => explode(' ', (string)$r['scopes'])], $s->fetchAll(PDO::FETCH_ASSOC));
}

/** End every AI app connection a person has (an administrator reset their password). Quiet if the tables are not there yet. */
function mcpOAuthEndAllFor(PDO $conn, int $analystId, int $byAnalyst, string $why): void
{
    try {
        $s = $conn->prepare('UPDATE oauth_tokens SET revoked = 1 WHERE analyst_id = ? AND revoked = 0');
        $s->execute([$analystId]);
        if ($s->rowCount() > 0) mcpOAuthLog($conn, $byAnalyst, 'connections_ended', ['analyst' => $analystId, 'why' => $why]);
    } catch (Throwable $e) { /* before Database Verification: nothing to end */ }
}

/** End a connection. $onlyAnalyst: a person may end only their own (Preferences); null = an administrator. */
function mcpOAuthRevokeGrant(PDO $conn, string $grantId, ?int $onlyAnalyst, int $byAnalyst): bool
{
    $sql = 'UPDATE oauth_tokens SET revoked = 1 WHERE grant_id = ? AND revoked = 0' . ($onlyAnalyst !== null ? ' AND analyst_id = ?' : '');
    $s = $conn->prepare($sql);
    $s->execute($onlyAnalyst !== null ? [$grantId, $onlyAnalyst] : [$grantId]);
    if ($s->rowCount() > 0) { mcpOAuthLog($conn, $byAnalyst, 'connection_revoked', ['grant' => $grantId]); return true; }
    return false;
}

/** "Claude was connected to your FreeITSM account" - when the setting says so. Never fails the sign-in. */
function mcpOAuthNotifyConnected(PDO $conn, int $analystId, string $app, array $scopes): void
{
    if (mcpOAuthSettings($conn)['mcp_oauth_notify'] !== '1') return;
    try {
        $s = $conn->prepare('SELECT full_name, email FROM analysts WHERE id = ?');
        $s->execute([$analystId]);
        $a = $s->fetch(PDO::FETCH_ASSOC);
        if (!$a || empty($a['email'])) return;
        require_once __DIR__ . '/self_service_email.php';
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $base = mcpOAuthBase();   // '' when no trusted address: the words stay, the link goes
        $where = $base !== '' ? '<a href="' . $h($base . 'system/preferences/#connected-apps') . '">Preferences &rarr; Connected apps</a>' : 'Preferences &rarr; Connected apps';
        $body = '<div style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #333; line-height: 1.6;">'
              . '<p>Hello ' . $h($a['full_name']) . ',</p>'
              . '<p><strong>' . $h($app) . '</strong> was connected to your FreeITSM account just now. It can read FreeITSM as you - only what you may see, and nothing it can change.</p>'
              . '<p>If this was not you, end the connection at once under ' . $where . ', and tell your administrator.</p></div>';
        ssSendSystemEmail($conn, (string)$a['email'], 'An AI app was connected to your FreeITSM account: ' . $app, $body, 'mcp_connect');
    } catch (Throwable $e) {
        error_log('mcp oauth notify: ' . $e->getMessage());
    }
}
