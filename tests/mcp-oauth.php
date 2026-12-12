<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP sign-in with OAuth (MCP-OAuth-Design, stages 1 and 2), end to end over real HTTP - this
 * test plays an AI app.
 *
 *   - OFF (the default): no discovery documents, and the MCP 401 does not point at sign-in
 *   - DISCOVERY: the 401 names the protected resource metadata; it names the authorization
 *     server; its metadata lists the endpoints, S256 only, public clients, CIMD
 *   - SIGN-IN: the consent screen names the app; Allow sends the person back with a code, the
 *     state and iss; Deny sends access_denied
 *   - TOKENS: the code swaps for tokens only with the right PKCE verifier, once; the access
 *     token works on the MCP endpoint (as the person, with the scopes' ticks); refresh rotates;
 *     a refresh token used twice ends the whole connection; revoke ends it
 *   - REFUSALS: an undeclared return address is shown on the page and NEVER redirected to; no
 *     PKCE, or plain PKCE, is refused; someone without "Connect AI apps" is refused; the
 *     consent page cannot be framed
 *   - THE FENCE (stage 2): an app document from a private address, or over plain HTTP, is refused
 *   - HARDENING (an independent review against RFC 9700, 12 Dec 2026): an expired code, a missing
 *     verifier, a different return address at the token endpoint, asking for more on refresh, an
 *     inactive person, a token for another address, two swaps of one code at the same moment, an
 *     unknown app at the token endpoint (nothing fetched, nothing saved), a blocked app, a password
 *     change, return-address rules for an app's own document, and the address ban shared with API keys
 *
 * ZZ fixtures (an app, an analyst without the permission, tokens, settings) removed afterwards.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_SESS_DIR=C:/wamp64/tmp FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/mcp-oauth.php
 *
 * @wiki MCP-OAuth-Design
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp_oauth.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}

echo "\nMCP sign-in with OAuth\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');
if ($url === '' || !mcpOAuthReady($conn)) exit("Set FREEITSM_TEST_URL, and run Database Verification first.\n");
$_SERVER['HTTP_HOST'] = parse_url($url, PHP_URL_HOST) . (parse_url($url, PHP_URL_PORT) ? ':' . parse_url($url, PHP_URL_PORT) : '');

$saved = [];
foreach (array_keys(MCP_OAUTH_DEFAULTS) as $k) { $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); $v = $s->fetchColumn(); $saved[$k] = $v === false ? null : $v; }
$set = function (array $kv) use ($conn) { foreach ($kv as $k => $v) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]); };
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$made = ['clients' => [], 'analysts' => [], 'sessions' => []];
$started = $conn->query('SELECT UTC_TIMESTAMP() - INTERVAL 2 SECOND')->fetchColumn();
$banKeys = ['api_failed_auth_limit', 'api_failed_auth_minutes'];
foreach ($banKeys as $k) { $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); $v = $s->fetchColumn(); $savedBan[$k] = $v === false ? null : $v; }
$csrf = str_repeat('a', 64);

/** A forged signed-in session for an analyst; returns its id. */
$session = function (int $analystId) use ($sessDir, $csrf, &$made): string {
    $sid = 'zzoa' . bin2hex(random_bytes(6));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analystId . ';analyst_name|s:2:"zz";csrf_token|s:64:"' . $csrf . '";');
    return $made['sessions'][] = $sid;
};
/** One HTTP request: [status, headers (lower-case name => value), body]. */
$http = function (string $method, string $path, array $opt = []) use ($url): array {
    $ch = curl_init(str_starts_with($path, 'http') ? $path : "$url/$path");
    $hdrs = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$hdrs) { if (str_contains($line, ':')) { [$n, $v] = explode(':', $line, 2); $hdrs[strtolower(trim($n))] = trim($v); } return strlen($line); }]);
    if (isset($opt['cookie'])) curl_setopt($ch, CURLOPT_COOKIE, 'PHPSESSID=' . $opt['cookie']);
    if (isset($opt['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opt['form']));
    if (isset($opt['json'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opt['json'])); $opt['headers'][] = 'Content-Type: application/json'; }
    if (isset($opt['headers'])) curl_setopt($ch, CURLOPT_HTTPHEADER, $opt['headers']);
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$status, $hdrs, $body];
};
$mcp = function (string $token, string $method = 'tools/list', array $params = []) use ($http): array {
    [$s, $h, $b] = $http('POST', 'api/mcp/', ['json' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], 'headers' => ['Authorization: Bearer ' . $token, 'Accept: application/json, text/event-stream']]);
    return [$s, $h, json_decode($b, true) ?: []];
};

try {
    $set(MCP_OAUTH_DEFAULTS);
    echo "\nOff (the default)\n";
    [$s] = $http('GET', 'api/oauth/metadata.php');
    ok('no authorization server metadata while off', $s === 404, $s);
    [$s, $h] = $http('POST', 'api/mcp/', ['json' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']]);
    ok('the MCP 401 does not point at sign-in while off', $s === 401 && !str_contains($h['www-authenticate'] ?? '', 'resource_metadata'), $h['www-authenticate'] ?? '');

    $set(['mcp_oauth_enabled' => '1', 'mcp_oauth_scopes' => '["mcp","mcp.people"]']);
    echo "\nDiscovery\n";
    [$s, $h] = $http('POST', 'api/mcp/', ['json' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']]);
    preg_match('/resource_metadata="([^"]+)"/', $h['www-authenticate'] ?? '', $m);
    ok('the MCP 401 names the protected resource metadata', $s === 401 && !empty($m[1]), $h['www-authenticate'] ?? '');
    [$s, , $b] = $http('GET', $m[1] ?? 'api/oauth/protected-resource.php');
    $pr = json_decode($b, true) ?: [];
    ok('it names the MCP resource and the authorization server', $s === 200 && str_ends_with($pr['resource'] ?? '', '/api/mcp/') && !empty($pr['authorization_servers'][0]), $pr);
    [$s, , $b] = $http('GET', 'api/oauth/.well-known/oauth-authorization-server');
    $md = json_decode($b, true) ?: [];
    ok('the server metadata, at the well-known address', $s === 200 && ($md['issuer'] ?? '') === ($pr['authorization_servers'][0] ?? '-') && str_ends_with($md['authorization_endpoint'] ?? '', 'oauth/authorize.php'), [$s, $md]);
    ok('...S256 only, public clients, client ID metadata documents', ($md['code_challenge_methods_supported'] ?? []) === ['S256'] && ($md['token_endpoint_auth_methods_supported'] ?? []) === ['none'] && !empty($md['client_id_metadata_document_supported']), $md);

    // Apps trim the slash (Claude's connector calls .../api/mcp): no 301, the challenge, and
    // metadata whose resource is the slash-less address the app used (RFC 9728).
    [$s, $h] = $http('POST', 'api/mcp', ['json' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']]);
    preg_match('/resource_metadata="([^"]+)"/', $h['www-authenticate'] ?? '', $m2);
    ok('.../api/mcp without the slash: the challenge, not a redirect', $s === 401 && !empty($m2[1]), [$s, $h['location'] ?? '', $h['www-authenticate'] ?? '']);
    [$s, , $b] = $http('GET', $m2[1] ?? 'api/oauth/protected-resource.php?form=bare');
    $pr2 = json_decode($b, true) ?: [];
    ok('...and its metadata names the resource without the slash', $s === 200 && str_ends_with($pr2['resource'] ?? '', '/api/mcp'), $pr2);
    [$s, $h] = $http('GET', 'api/mcp/');
    ok('a GET with no credential (an app working out the sign-in) gets the challenge too', $s === 401 && str_contains($h['www-authenticate'] ?? '', 'resource_metadata'), [$s, $h['www-authenticate'] ?? '']);

    echo "\nSign-in\n";
    $redirect = 'http://localhost/zz-mcp-callback';
    $clientId = mcpOAuthAddClient($conn, 'ZZ Test Assistant', [$redirect], $admin);
    $made['clients'][] = $clientId;
    $verifier = mcpOAuthRandom(48);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $q = ['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
          'scope' => 'mcp mcp.people mcp.ticket_messages', 'state' => 'zz-state-1', 'resource' => $pr['resource']];
    $sid = $session($admin);
    [$s, $h, $b] = $http('GET', 'oauth/authorize.php?' . http_build_query($q), ['cookie' => $sid]);
    ok('the consent screen names the app and what it may read', $s === 200 && str_contains($b, 'ZZ Test Assistant') && str_contains($b, 'contact details'), $s);
    ok('...but not a scope the administrator has not allowed', !str_contains($b, 'customers'), 'ticket_messages offered');
    ok('...and cannot be framed', ($h['x-frame-options'] ?? '') === 'DENY', $h);
    [$s, $h] = $http('POST', 'oauth/authorize.php', ['cookie' => $sid, 'form' => $q + ['decision' => 'allow', '_csrf_token' => $csrf]]);
    $loc = $h['location'] ?? '';
    parse_str((string)parse_url($loc, PHP_URL_QUERY), $back);
    ok('Allow sends the person back to the app with a code, the state and iss', $s === 302 && str_starts_with($loc, $redirect) && !empty($back['code']) && ($back['state'] ?? '') === 'zz-state-1' && !empty($back['iss']), $loc);
    [$s, $h] = $http('POST', 'oauth/authorize.php', ['cookie' => $sid, 'form' => $q + ['decision' => 'deny', '_csrf_token' => $csrf]]);
    ok('Deny sends access_denied', str_contains($h['location'] ?? '', 'error=access_denied'), $h['location'] ?? '');

    echo "\nTokens\n";
    $tok = fn(array $f) => (function () use ($http, $f) { [$s, , $b] = $http('POST', 'api/oauth/token.php', ['form' => $f]); return [$s, json_decode($b, true) ?: []]; })();
    [$s, $t] = $tok(['grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_verifier' => 'wrong-' . $verifier, 'resource' => $pr['resource']]);
    ok('a wrong PKCE verifier is refused', $s === 400 && ($t['error'] ?? '') === 'invalid_grant', [$s, $t]);
    [$s, $h] = $http('POST', 'oauth/authorize.php', ['cookie' => $sid, 'form' => $q + ['decision' => 'allow', '_csrf_token' => $csrf]]);
    parse_str((string)parse_url($h['location'] ?? '', PHP_URL_QUERY), $back);
    [$s, $t] = $tok(['grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_verifier' => $verifier, 'resource' => $pr['resource']]);
    ok('the right verifier gets an access token and a refresh token', $s === 200 && str_starts_with($t['access_token'] ?? '', 'fitsmo_') && !empty($t['refresh_token']) && ($t['token_type'] ?? '') === 'Bearer', [$s, $t]);
    ok('...with the allowed scopes only', ($t['scope'] ?? '') === 'mcp mcp.people', $t['scope'] ?? '');
    [$s2, $t2] = $tok(['grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_verifier' => $verifier]);
    ok('a code works once', $s2 === 400 && ($t2['error'] ?? '') === 'invalid_grant', [$s2, $t2]);
    [$s, , $r] = $mcp($t['access_token']);
    ok('the access token works on the MCP endpoint, as the person', $s === 200 && count($r['result']['tools'] ?? []) > 5, [$s, $r['error'] ?? '']);
    // Read from the token's record: from the command line the install's base path differs, so
    // mcpOAuthAuthenticate() would rightly call it a token for another address.
    $row = $conn->prepare('SELECT analyst_id, scopes FROM oauth_tokens WHERE access_hash = ?');
    $row->execute([hash('sha256', $t['access_token'])]);
    $row = $row->fetch(PDO::FETCH_ASSOC);
    ok('...as the person, with the ticks its scopes stand for', $row && (int)$row['analyst_id'] === $admin && mcpOAuthTicks(explode(' ', $row['scopes'])) === ['read', 'people_details'], $row);

    [$s, $r1] = $tok(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => $clientId]);
    ok('refresh gives a new pair (rotation)', $s === 200 && !empty($r1['access_token']) && $r1['refresh_token'] !== $t['refresh_token'], [$s, $r1]);
    [$s] = $mcp($r1['access_token']);
    ok('...and the new access token works', $s === 200);
    [$s, $r2] = $tok(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => $clientId]);
    ok('the OLD refresh token used again is refused...', $s === 400 && ($r2['error'] ?? '') === 'invalid_grant', [$s, $r2]);
    [$s] = $mcp($r1['access_token']);
    ok('...and the whole connection is ended (it was copied)', $s === 401, $s);

    // A fresh connection, then revoke.
    [, $h] = $http('POST', 'oauth/authorize.php', ['cookie' => $sid, 'form' => $q + ['decision' => 'allow', '_csrf_token' => $csrf]]);
    parse_str((string)parse_url($h['location'] ?? '', PHP_URL_QUERY), $back);
    [, $t3] = $tok(['grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_verifier' => $verifier]);
    ok('the connection is listed for the person', (bool)array_filter(mcpOAuthConnections($conn, $admin), fn($c) => $c['app'] === 'ZZ Test Assistant'));
    $http('POST', 'api/oauth/revoke.php', ['form' => ['token' => $t3['refresh_token']]]);
    [$s] = $mcp($t3['access_token']);
    ok('revoking a token ends its connection', $s === 401, $s);

    echo "\nRefusals\n";
    [$s, $h, $b] = $http('GET', 'oauth/authorize.php?' . http_build_query(['redirect_uri' => 'https://evil.example/steal'] + $q), ['cookie' => $sid]);
    ok('an undeclared return address is shown on the page, never redirected to', $s === 200 && empty($h['location']) && str_contains($b, 'has not declared'), [$s, $h['location'] ?? '']);
    [$s, $h] = $http('GET', 'oauth/authorize.php?' . http_build_query(['code_challenge_method' => 'plain'] + $q), ['cookie' => $sid]);
    ok('plain PKCE is refused (sent back to the app as invalid_request)', str_contains($h['location'] ?? '', 'error=invalid_request'), $h['location'] ?? '');
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime) VALUES (?, '!', 'ZZ no permission', ?, 1, 0, 1, 1, UTC_TIMESTAMP())")
         ->execute(['zzoauth' . bin2hex(random_bytes(3)), 'zz.oauth.' . bin2hex(random_bytes(3)) . '@example.invalid']);
    $plain = $made['analysts'][] = (int)$conn->lastInsertId();
    [$s, $h, $b] = $http('GET', 'oauth/authorize.php?' . http_build_query($q), ['cookie' => $session($plain)]);
    ok('someone without "Connect AI apps" is refused, with nothing connected', $s === 200 && empty($h['location']) && str_contains($b, 'permission'), $s);
    [$s, $h] = $http('GET', 'oauth/authorize.php?' . http_build_query($q));
    ok('signed out: sent to the login page first', $s === 302 && str_contains($h['location'] ?? '', 'auth/login.php'), $h['location'] ?? '');

    echo "\nThe fence around an app's own document (stage 2)\n";
    $err = fn(string $u) => (function () use ($conn, $u) { try { mcpOAuthFetchClientDocument($conn, $u); return ''; } catch (Throwable $e) { return $e->getMessage(); } })();
    ok('a private address is refused', str_contains($err('https://127.0.0.1/app.json'), 'private'), $err('https://127.0.0.1/app.json'));
    ok('plain HTTP is refused', $err('http://example.com/app.json') !== '');
    ok('an address with no path is refused', $err('https://example.com/') !== '');
    $set(['mcp_oauth_app_policy' => 'approved']);
    $conn->prepare('UPDATE oauth_clients SET is_approved = 0 WHERE client_id_hash = ?')->execute([hash('sha256', $clientId)]);
    [, $h] = $http('GET', 'oauth/authorize.php?' . http_build_query($q), ['cookie' => $sid]);
    ok('"only apps I have approved": an unapproved app is turned away', str_contains($h['location'] ?? '', 'error=unauthorized_client'), $h['location'] ?? '');
    $set(['mcp_oauth_app_policy' => 'any']);

    echo "\nHardening (RFC 9700 review)\n";
    $set(['mcp_oauth_access_ttl' => MCP_OAUTH_DEFAULTS['mcp_oauth_access_ttl']]);
    $allow = function () use ($http, $sid, $q, $csrf): string {
        [, $h] = $http('POST', 'oauth/authorize.php', ['cookie' => $sid, 'form' => $q + ['decision' => 'allow', '_csrf_token' => $csrf]]);
        parse_str((string)parse_url($h['location'] ?? '', PHP_URL_QUERY), $b);
        return (string)($b['code'] ?? '');
    };
    $swap = fn(string $code, array $extra = []) => $tok($extra + ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_verifier' => $verifier]);
    [$s, $t] = $swap($allow());
    ok('access lasts 15 minutes by default', $s === 200 && (int)($t['expires_in'] ?? 0) === 900, [$s, $t['expires_in'] ?? null]);
    $code = $allow();
    $conn->prepare('UPDATE oauth_codes SET expires_datetime = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE code_hash = ?')->execute([hash('sha256', $code)]);
    [$s, $x] = $swap($code);
    ok('an expired code is refused', $s === 400 && ($x['error'] ?? '') === 'invalid_grant', [$s, $x]);
    [$s, $x] = $swap($allow(), ['code_verifier' => '']);
    ok('a missing PKCE verifier is refused', $s === 400 && ($x['error'] ?? '') === 'invalid_grant', [$s, $x]);
    [$s, $x] = $swap($allow(), ['redirect_uri' => 'http://localhost/zz-other-callback']);
    ok('a different return address at the token endpoint is refused', $s === 400 && ($x['error'] ?? '') === 'invalid_grant', [$s, $x]);
    [$s, $x] = $tok(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => $clientId, 'scope' => 'mcp mcp.people mcp.ticket_text mcp.ticket_messages']);
    ok('refresh never widens: asking for more gets no more than was granted', $s === 200 && ($x['scope'] ?? '') === 'mcp mcp.people', [$s, $x['scope'] ?? '']);
    // Two swaps of one code at the same moment: exactly one wins (the atomic claim).
    $code = $allow(); $mh = curl_multi_init(); $hs = [];
    foreach ([1, 2] as $i) {
        $ch = curl_init("$url/api/oauth/token.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_verifier' => $verifier])]);
        curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run);
    $codes = array_map(fn($ch) => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $hs);
    sort($codes);
    ok('two swaps of one code at the same moment: exactly one wins', $codes === [200, 400], $codes);
    // An inactive person, and a token for another address (another install), are refused on MCP.
    [, $u] = $swap($allow());
    $conn->prepare('UPDATE analysts SET is_active = 0 WHERE id = ?')->execute([$admin]);
    [$s] = $mcp($u['access_token']);
    $conn->prepare('UPDATE analysts SET is_active = 1 WHERE id = ?')->execute([$admin]);
    ok('a person made inactive: their token stops working', $s === 401, $s);
    [$s] = $mcp($u['access_token']);
    ok('...and works again once they are active (the control)', $s === 200, $s);
    $conn->prepare("UPDATE oauth_tokens SET resource = 'https://itsm.company-b.example/api/mcp/' WHERE access_hash = ?")->execute([hash('sha256', $u['access_token'])]);
    [$s] = $mcp($u['access_token']);
    ok('a token issued for another address (another install) is refused', $s === 401, $s);
    // Unknown app at the token endpoint: nothing fetched, nothing saved.
    $stranger = 'https://zz-stranger.example/oauth/client.json';
    [$s, $x] = $tok(['grant_type' => 'authorization_code', 'code' => 'zz', 'client_id' => $stranger, 'code_verifier' => 'zz']);
    $n = $conn->prepare('SELECT COUNT(*) FROM oauth_clients WHERE client_id_hash = ?'); $n->execute([hash('sha256', $stranger)]);
    ok('an unknown app at the token endpoint: refused, nothing fetched or saved', $s === 401 && (int)$n->fetchColumn() === 0, [$s, $x]);
    // Return addresses: the same rule for an app's own document as for one added by hand.
    ok('return addresses: javascript:, data:, plain http and fragments are never accepted',
        !mcpOAuthRedirectOk('javascript:alert(1)') && !mcpOAuthRedirectOk('data:text/html,x') && !mcpOAuthRedirectOk('http://evil.example/cb')
        && !mcpOAuthRedirectOk('https://a.example/cb#x') && mcpOAuthRedirectOk('https://claude.ai/api/mcp/auth_callback') && mcpOAuthRedirectOk('http://127.0.0.1:33418/cb'));
    // A password change ends connections made before it (keep-signed-in does the same).
    [, $v] = $swap($allow());
    $pw = $conn->prepare('SELECT password_changed_datetime FROM analysts WHERE id = ?'); $pw->execute([$admin]); $pwWas = $pw->fetchColumn() ?: null;
    $conn->prepare('UPDATE oauth_tokens SET created_datetime = created_datetime - INTERVAL 1 MINUTE WHERE grant_id = (SELECT g FROM (SELECT grant_id AS g FROM oauth_tokens WHERE access_hash = ?) z)')->execute([hash('sha256', $v['access_token'])]);
    $conn->prepare('UPDATE analysts SET password_changed_datetime = UTC_TIMESTAMP() - INTERVAL 10 SECOND WHERE id = ?')->execute([$admin]);
    [$s] = $mcp($v['access_token']);
    [$s2, $x] = $tok(['grant_type' => 'refresh_token', 'refresh_token' => $v['refresh_token'], 'client_id' => $clientId]);
    $conn->prepare('UPDATE analysts SET password_changed_datetime = ? WHERE id = ?')->execute([$pwWas, $admin]);
    ok('after a password change: the token stops and cannot be renewed', $s === 401 && $s2 === 400, [$s, $s2, $x]);
    // An administrator resetting the password ends every connection (api/tickets/reset_analyst_password.php).
    [, $w] = $swap($allow());
    mcpOAuthEndAllFor($conn, $admin, $admin, 'zz test');
    [$s] = $mcp($w['access_token']);
    ok('an administrator\'s password reset ends all their connections', $s === 401, $s);
    // Block: everyone's connection ends, and the app cannot come back - under the "any app" policy.
    [, $y] = $swap($allow());
    $cid = (int)$conn->query("SELECT id FROM oauth_clients WHERE client_id_hash = " . $conn->quote(hash('sha256', $clientId)))->fetchColumn();
    mcpOAuthSetClient($conn, $cid, 'block', $admin);
    [$s] = $mcp($y['access_token']);
    [, $h] = $http('GET', 'oauth/authorize.php?' . http_build_query($q), ['cookie' => $sid]);
    [$s3] = $tok(['grant_type' => 'refresh_token', 'refresh_token' => $y['refresh_token'], 'client_id' => $clientId]);
    ok('a blocked app: its connections end, the consent page and the token endpoint refuse it', $s === 401 && str_contains($h['location'] ?? '', 'error=unauthorized_client') && $s3 !== 200, [$s, $h['location'] ?? '', $s3]);
    mcpOAuthSetClient($conn, $cid, 'unblock', $admin);
    ok('...and unblocked, it may connect again (the control)', $allow() !== '');
    // The address ban, shared with API keys: a guess counts, an expired genuine token does not.
    $cnt = fn() => (int)$conn->query("SELECT COUNT(*) FROM api_key_events WHERE event = 'auth_failed' AND created_datetime >= " . $conn->quote($started))->fetchColumn();
    $before = $cnt();
    $tok(['grant_type' => 'authorization_code', 'code' => 'zz-guess', 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_verifier' => $verifier]);
    ok('a guessed code counts towards the address ban', $cnt() === $before + 1, [$before, $cnt()]);
    [, $e] = $swap($allow());
    $conn->prepare('UPDATE oauth_tokens SET access_expires = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE access_hash = ?')->execute([hash('sha256', $e['access_token'])]);
    $before = $cnt();
    [$s] = $mcp($e['access_token']);
    ok('an expired genuine token is refused but does NOT count (apps meet them in normal use)', $s === 401 && $cnt() === $before, [$s, $before, $cnt()]);
    $before = $cnt();
    [$s] = $mcp('fitsmo_zz-never-issued');
    ok('a token never issued here counts', $s === 401 && $cnt() === $before + 1, [$s, $before, $cnt()]);
    // At the limit: refused before anything is looked at. (Set the limit to what is already
    // counted, so the alert email - sent only when a request reaches the limit - never fires.)
    $set(['api_failed_auth_limit' => (string)max(1, $cnt()), 'api_failed_auth_minutes' => '15']);
    [$s, $x] = $swap($allow());
    [$s2] = $mcp($e['access_token']);
    ok('an address at the limit is refused by the token endpoint and MCP (429)', $s === 429 && ($x['error'] ?? '') === 'slow_down' && $s2 === 429, [$s, $x, $s2]);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['sessions'] as $sid) @unlink("$sessDir/sess_$sid");
    foreach ($made['clients'] as $cid) {
        $h = hash('sha256', $cid);
        foreach (['oauth_tokens', 'oauth_codes', 'oauth_clients'] as $tb) $conn->prepare("DELETE FROM $tb WHERE client_id_hash = ?")->execute([$h]);
    }
    foreach ($made['analysts'] as $a) $conn->exec('DELETE FROM analysts WHERE id = ' . (int)$a);
    foreach ($saved as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
    foreach ($savedBan ?? [] as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
    // Everything this run logged - the sign-in log and the address-ban counter it fed.
    $conn->prepare("DELETE FROM system_logs WHERE log_type = 'mcp_oauth' AND created_datetime >= ?")->execute([$started]);
    $conn->prepare("DELETE FROM api_key_events WHERE event IN ('auth_failed', 'address_blocked') AND created_datetime >= ?")->execute([$started]);
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
