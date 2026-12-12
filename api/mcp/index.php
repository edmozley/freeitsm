<?php
/**
 * FreeITSM MCP server (3.2.0) - the Model Context Protocol, so an AI assistant
 * (Claude Code, Claude Desktop, any MCP client) can read FreeITSM as the
 * analyst an API key belongs to.
 *
 * TRANSPORT: MCP "Streamable HTTP", stateless. One URL; the client POSTs a
 * JSON-RPC 2.0 message and gets a JSON reply (no event stream - every tool here
 * answers at once, so there is nothing to stream). No session is kept: each
 * request is authenticated on its own, exactly like the REST API.
 *
 * TWO PROTOCOL ERAS, one endpoint (MCP-OAuth-Design stage 0, 6.6.0):
 *
 *   LEGACY (2025-06-18 and older) - a handshake, then calls:
 *     initialize                 -> protocol version, capabilities (tools), server info
 *     notifications/initialized  -> 202, no body
 *     ping                       -> {}
 *     tools/list, tools/call     -> as below
 *
 *   MODERN (2026-07-28) - no handshake; EVERY request carries its version, client
 *   and capabilities in params._meta, and the same in headers:
 *     server/discover            -> supported versions, capabilities, server info, instructions
 *     tools/list                 -> the tools THIS key may use (includes/mcp/tools.php)
 *     tools/call                 -> runs one; the answer is text content
 *   Results carry resultType 'complete' and the server info in _meta; tools/list and
 *   server/discover carry ttlMs / cacheScope ('private' - they depend on the key).
 *
 * TRAP: the era is chosen PER REQUEST by the presence of the modern _meta version (or the
 * modern-only server/discover). A request without it is served exactly as before 6.6.0,
 * so every client already configured keeps working - never require the modern fields of
 * a legacy request.
 *
 * AUTH: the REST API's keys (System -> API), as "Authorization: Bearer <key>",
 * needing the `mcp.read` permission. Same expiry, rate limit and last-used stamp
 * (apiAuthenticate). What a key may then see is decided per tool - the
 * analyst's module access and capabilities, and the key's company scope - in
 * includes/mcp/tools.php. Read-only: nothing here writes.
 *
 * ⚠️ ORIGIN: a request from a web page carrying an Origin that is not this
 * server's own Host is refused; MCP clients send none. Said plainly (security
 * review): this does NOT stop DNS rebinding - there the Origin and the Host are
 * both the attacker's name. What protects this endpoint from a browser is that
 * it takes ONLY a bearer key: no cookies, no CORS headers, OPTIONS is 405, so a
 * page can never send a credential here. This check is a second, cheap fence.
 */

require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/tenancy.php';
require_once dirname(__DIR__) . '/v1/lib/response.php';
require_once dirname(__DIR__) . '/v1/lib/permissions.php';
require_once dirname(__DIR__) . '/v1/lib/auth.php';
require_once dirname(__DIR__, 2) . '/includes/mcp/tools.php';
require_once dirname(__DIR__, 2) . '/includes/system_name.php';

ini_set('display_errors', '0');
const MCP_PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];   // legacy: negotiated by initialize
const MCP_MODERN_VERSIONS = ['2026-07-28'];                                  // modern: per request, in _meta
const MCP_SERVER_VERSION = '1.1.0';
const MCP_META_VERSION = 'io.modelcontextprotocol/protocolVersion';
const MCP_META_CAPS = 'io.modelcontextprotocol/clientCapabilities';

/**
 * Sends an HTTP status and, when given, a JSON body, then stops.
 *
 * @param int $status  the HTTP status to send
 * @param ?array $body  the JSON body to send; null sends no body
 */
function mcpReply(int $status, ?array $body = null): void
{
    http_response_code($status);
    if ($body !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    exit;
}
/**
 * Sends a JSON-RPC 2.0 success response for request $id, then stops.
 *
 * @param mixed $id  the JSON-RPC request id being answered (string, number or null), echoed back as given
 * @param mixed $result  the method's result, sent as the response's result member
 */
function mcpResult($id, $result): void { mcpReply(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]); }
/**
 * Sends a JSON-RPC 2.0 error response (code and message) for request $id with HTTP 200,
 * as JSON-RPC expects, then stops.
 *
 * @param mixed $id  the JSON-RPC request id being answered; null when the request could not be read
 * @param int $code  the JSON-RPC error code, e.g. -32700 parse error, -32600 invalid request
 * @param string $message  the error message for the client
 */
function mcpRpcError($id, int $code, string $message): void { mcpReply(200, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]); }
/**
 * A JSON-RPC error with the HTTP status the 2026-07-28 transport asks for (400 for a bad
 * request or a header mismatch, 404 for an unknown method), then stops.
 *
 * @param mixed $id  the request id
 * @param int $status  the HTTP status
 * @param int $code  the JSON-RPC error code (-32602, -32020 HeaderMismatch, -32022 UnsupportedProtocolVersion, -32601)
 * @param string $message  the error message
 * @param ?array $data  the error's data member, when the spec defines one
 */
function mcpModernError($id, int $status, int $code, string $message, ?array $data = null): void
{
    $err = ['code' => $code, 'message' => $message];
    if ($data !== null) $err['data'] = $data;
    mcpReply($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => $err]);
}
/** A request header by its name, case-insensitively; null when absent. */
function mcpHeader(string $name): ?string
{
    $k = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return isset($_SERVER[$k]) ? (string)$_SERVER[$k] : null;
}

/** What the assistant is told about this server - the same in both eras. */
function mcpInstructions(array $apiKey): string
{
    return 'FreeITSM, read-only, as ' . ($apiKey['analyst_name'] ?? 'the key\'s analyst') . '. '
         . 'You see what that analyst may see. Projects are referred to by code (PRJ-0042, or the number an install gives them); tickets by their number. '
         . 'Health in Projects is worked out from the plan - green, amber or red - and the tools say why.';
}

set_exception_handler(function ($e) {
    error_log('MCP uncaught: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    mcpReply(500, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32603, 'message' => 'Internal error']]);
});

// ---- Origin (DNS rebinding) ------------------------------------------------
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $host = strtolower((string)parse_url($origin, PHP_URL_HOST));
    $self = strtolower((string)parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));   // IPv6-safe
    if ($host === '' || $host !== $self) mcpReply(403, ['error' => 'Origin not allowed.']);
}

// ---- The "sign in first" challenge -------------------------------------------
// With MCP sign-in switched on, it names the protected resource metadata, which is how an
// AI app's "Add connector" finds FreeITSM's sign-in.
// TRAP: apps trim the trailing slash (Claude calls .../api/mcp - the root .htaccess serves
// it without Apache's 301, which apps do not follow on a POST). RFC 9728 says the metadata's
// "resource" must be the address the app used, so the link says which form it was.
require_once dirname(__DIR__, 2) . '/includes/mcp_oauth.php';
$conn = connectToDatabase();
$oauthOn = mcpOAuthEnabled($conn);
$bare = !str_ends_with((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
$challenge = 'Bearer realm="FreeITSM MCP"' . ($oauthOn ? ', resource_metadata="' . mcpOAuthBase() . 'api/oauth/protected-resource.php' . ($bare ? '?form=bare' : '') . '", scope="mcp"' : '');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' || $method === 'DELETE') {
    // A probe with no credential ("what sign-in does this server use?") gets the challenge,
    // like a POST would; with one, there is no stream and no session to end: the spec's 405.
    if (apiExtractKey() === null) { header('WWW-Authenticate: ' . $challenge); mcpReply(401); }
    header('Allow: POST');
    mcpReply(405);
}
if ($method !== 'POST') { header('Allow: POST'); mcpReply(405); }

// GH #287: one row in the API activity log for this call.
require_once __DIR__ . '/../../includes/api_security.php';
apiActivityStart('mcp');

// ---- Auth: an API key, or (MCP sign-in, MCP-OAuth-Design) a token from signing in ----
// A missing credential is answered with the challenge above. The rest - unknown, disabled,
// expired, rate-limited keys - is apiAuthenticate()'s.
$raw = apiExtractKey();
if ($raw === null) {
    header('WWW-Authenticate: ' . $challenge);
    mcpReply(401, ['error' => $oauthOn
        ? 'Sign in to FreeITSM from your AI app, or send an API key from System - API as "Authorization: Bearer <key>".'
        : 'Send an API key from System - API as "Authorization: Bearer <key>". It needs the MCP permission.']);
}
if (str_starts_with($raw, 'fitsmo_')) {
    // TRAP: a sign-in token is checked by mcpOAuthAuthenticate() - this person, still active,
    // still holding the permission, a token for THIS endpoint - and becomes the same shape an
    // API key is, so every tool below treats it exactly as it treats a key.
    // The same address ban as API keys (apiAuthenticate() checks it for them).
    if (mcpOAuthAddressBlocked($conn)) mcpReply(429, ['error' => 'Too many failed attempts from this address. Try again later.']);
    $apiKey = mcpOAuthAuthenticate($conn, $raw);
    if ($apiKey === null) {
        // Only a token never issued here counts towards the ban - apps send expired ones in normal use.
        if (!mcpOAuthTokenKnown($conn, $raw)) {
            require_once dirname(__DIR__, 2) . '/includes/api_security.php';
            apiAuthFailed($conn, 'An MCP request with a sign-in token this install never issued.');
        }
        header('WWW-Authenticate: ' . $challenge . ', error="invalid_token"');
        mcpReply(401, ['error' => 'This sign-in has expired or been ended. Sign in to FreeITSM again from your AI app.']);
    }
    $GLOBALS['FREEITSM_API_CONN'] = $conn;
} else {
    $apiKey = apiAuthenticate($conn);
}
// Never wider than the analyst the key acts as (includes/mcp/tools.php).
$apiKey['company_scope'] = mcpEffectiveScope($conn, $apiKey);
$perms = $apiKey['permissions'] ?? [];
if (!in_array('read', $perms['mcp'] ?? [], true)) {
    mcpReply(403, ['error' => "This API key does not have the 'mcp.read' permission (System - API)."]);
}

// ---- JSON-RPC -------------------------------------------------------------------
$raw = file_get_contents('php://input');
$msg = json_decode((string)$raw, true);
if (!is_array($msg)) mcpRpcError(null, -32700, 'Parse error');
if ($msg !== [] && array_is_list($msg)) mcpRpcError(null, -32600, 'Batches are not supported (MCP 2025-06-18 removed them).');
if (($msg['jsonrpc'] ?? '') !== '2.0' || !isset($msg['method']) || !is_string($msg['method'])) mcpRpcError($msg['id'] ?? null, -32600, 'Invalid Request');

$isNotification = !array_key_exists('id', $msg);
$id = $msg['id'] ?? null;
$params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

// A notification (or a response the client sends back) gets 202 and nothing else.
if ($isNotification) mcpReply(202);

// ---- 2026-07-28 (modern): checked here, then answered below ---------------------
$meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
// A legacy version named in _meta (a client that picked it from our "supported" list)
// is served the legacy way - only a modern or unknown version takes the modern path.
$modern = (array_key_exists(MCP_META_VERSION, $meta) && !in_array($meta[MCP_META_VERSION], MCP_PROTOCOL_VERSIONS, true))
          || $msg['method'] === 'server/discover';
if ($modern) {
    $ver = $meta[MCP_META_VERSION] ?? null;
    if (!is_string($ver) || $ver === '' || !is_array($meta[MCP_META_CAPS] ?? null)) {
        mcpModernError($id, 400, -32602, 'Every request needs params._meta with "' . MCP_META_VERSION . '" and "' . MCP_META_CAPS . '".');
    }
    if (!in_array($ver, MCP_MODERN_VERSIONS, true)) {
        mcpModernError($id, 400, -32022, 'Unsupported protocol version', ['supported' => array_merge(MCP_MODERN_VERSIONS, MCP_PROTOCOL_VERSIONS), 'requested' => $ver]);
    }
    // The headers must say what the body says (a proxy or gateway routes on them).
    $hv = mcpHeader('MCP-Protocol-Version');
    if ($hv !== $ver) mcpModernError($id, 400, -32020, "Header mismatch: MCP-Protocol-Version header value '" . ($hv ?? '') . "' does not match body value '$ver'");
    $hm = mcpHeader('Mcp-Method');
    if ($hm !== $msg['method']) mcpModernError($id, 400, -32020, "Header mismatch: Mcp-Method header value '" . ($hm ?? '') . "' does not match body value '{$msg['method']}'");
    if ($msg['method'] === 'tools/call') {
        $hn = mcpHeader('Mcp-Name');
        $bn = (string)($params['name'] ?? '');
        if ($hn !== null && str_starts_with($hn, '=?base64?') && str_ends_with($hn, '?=')) $hn = base64_decode(substr($hn, 9, -2), true);
        if ($hn !== $bn) mcpModernError($id, 400, -32020, "Header mismatch: Mcp-Name header value '" . ($hn ?? '') . "' does not match body value '$bn'");
    }
    $serverInfo = ['name' => 'freeitsm', 'title' => systemName(), 'version' => MCP_SERVER_VERSION];
    $done = fn(array $r) => mcpResult($id, ['resultType' => 'complete'] + $r + ['_meta' => ['io.modelcontextprotocol/serverInfo' => $serverInfo]]);
    switch ($msg['method']) {
        case 'server/discover':
            // 'private': the instructions name the key's analyst, and the tools depend on the key.
            $done(['supportedVersions' => MCP_MODERN_VERSIONS, 'capabilities' => ['tools' => ['listChanged' => false]],
                   'instructions' => mcpInstructions($apiKey), 'ttlMs' => 3600000, 'cacheScope' => 'private']);
        case 'tools/list':
            $done(['tools' => mcpToolsFor($conn, $apiKey), 'ttlMs' => 300000, 'cacheScope' => 'private']);
        case 'tools/call':
            $name = (string)($params['name'] ?? '');
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $r = mcpRunTool($conn, $apiKey, $name, $args);
            if ($r === null) mcpModernError($id, 400, -32602, 'Unknown tool: ' . $name);
            $done(['content' => [['type' => 'text', 'text' => $r[0]]], 'isError' => $r[1]]);
        default:
            // initialize, ping and the rest do not exist in this revision.
            mcpModernError($id, 404, -32601, 'Method not found: ' . $msg['method']);
    }
}

// ---- 2025-06-18 and older (legacy): unchanged ------------------------------------
switch ($msg['method']) {
    case 'initialize':
        $asked = (string)($params['protocolVersion'] ?? '');
        mcpResult($id, [
            'protocolVersion' => in_array($asked, MCP_PROTOCOL_VERSIONS, true) ? $asked : MCP_PROTOCOL_VERSIONS[0],
            'capabilities'    => ['tools' => ['listChanged' => false]],
            'serverInfo'      => ['name' => 'freeitsm', 'title' => systemName(), 'version' => MCP_SERVER_VERSION],
            'instructions'    => mcpInstructions($apiKey),
        ]);
        // no break: mcpResult exits
    case 'ping':
        mcpResult($id, new stdClass());
    case 'tools/list':
        mcpResult($id, ['tools' => mcpToolsFor($conn, $apiKey)]);
    case 'tools/call':
        $name = (string)($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $r = mcpRunTool($conn, $apiKey, $name, $args);
        if ($r === null) mcpRpcError($id, -32602, 'Unknown tool: ' . $name);
        mcpResult($id, ['content' => [['type' => 'text', 'text' => $r[0]]], 'isError' => $r[1]]);
    default:
        mcpRpcError($id, -32601, 'Method not found: ' . $msg['method']);
}
