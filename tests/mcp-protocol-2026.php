<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The MCP server speaks the 2026-07-28 protocol alongside 2025-06-18 (MCP-OAuth-Design,
 * stage 0) - over real HTTP, through api/mcp/.
 *
 *   - LEGACY, unchanged (the control): initialize answers with a version and server info;
 *     ping; tools/list and tools/call with no _meta answer as before
 *   - MODERN: server/discover (supported versions, capabilities, server info, instructions,
 *     ttlMs / cacheScope); tools/list and tools/call with per-request _meta and the headers
 *     answer with resultType 'complete' and server info in _meta
 *   - MODERN REFUSALS: a missing clientCapabilities (400, -32602); an unknown version (400,
 *     -32022 naming what is supported); the version, method and tool-name headers not matching
 *     the body (400, -32020); a removed method (initialize, ping) is not found (404, -32601)
 *   - a legacy version named in _meta is served the legacy way
 *
 * A ZZ API key with mcp.read, removed afterwards.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/mcp-protocol-2026.php
 *
 * @wiki MCP-OAuth-Design
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}

echo "\nMCP 2026-07-28 alongside 2025-06-18\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes a ZZ key.\n");
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($url === '') exit("Set FREEITSM_TEST_URL - this test calls the MCP endpoint over HTTP.\n");

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$k = 'fitsm_' . bin2hex(random_bytes(24));
$conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
     ->execute(['ZZ mcp 2026 key', substr($k, 0, 12), hash('sha256', $k), $admin, json_encode(['mcp' => ['read']])]);
$keyId = (int)$conn->lastInsertId();

/** One POST: [HTTP status, decoded body]. $headers are extra request headers. */
$post = function (array $body, array $headers = []) use ($url, $k): array {
    $ch = curl_init("$url/api/mcp/");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . $k, 'Content-Type: application/json', 'Accept: application/json, text/event-stream'], $headers)]);
    $b = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$status, json_decode($b, true) ?: ['raw' => substr($b, 0, 200)]];
};
$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 'ZZ test', 'version' => '1'],
         'io.modelcontextprotocol/clientCapabilities' => new stdClass()];
/** A modern request with the right headers; $override replaces headers by name. */
$modern = function (string $method, array $params = [], array $override = []) use ($post, $meta): array {
    $params['_meta'] = $override['_meta'] ?? $meta;
    $h = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method];
    if ($method === 'tools/call') $h['Mcp-Name'] = (string)($params['name'] ?? '');
    foreach ($override as $n => $v) if ($n !== '_meta') { if ($v === null) unset($h[$n]); else $h[$n] = $v; }
    return $post(['jsonrpc' => '2.0', 'id' => 'r1', 'method' => $method, 'params' => $params], array_map(fn($n, $v) => "$n: $v", array_keys($h), $h));
};

try {
    echo "\nLegacy (2025-06-18) - unchanged\n";
    [$s, $r] = $post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'zz', 'version' => '1']]]);
    ok('initialize answers with the version and server info', $s === 200 && ($r['result']['protocolVersion'] ?? '') === '2025-06-18' && ($r['result']['serverInfo']['name'] ?? '') === 'freeitsm', [$s, $r]);
    [$s, $r] = $post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
    ok('ping still answers', $s === 200 && isset($r['result']), [$s, $r]);
    [$s, $r] = $post(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
    $legacyTools = array_column($r['result']['tools'] ?? [], 'name');
    ok('tools/list with no _meta answers as before (no resultType)', $s === 200 && count($legacyTools) > 5 && !isset($r['result']['resultType']), [$s, count($legacyTools)]);
    [$s, $r] = $post(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'access_overview', 'arguments' => new stdClass()]]);
    ok('tools/call with no _meta answers as before', $s === 200 && isset($r['result']['content'][0]['text']), [$s, $r]);

    echo "\nModern (2026-07-28)\n";
    [$s, $r] = $modern('server/discover');
    ok('server/discover: supported versions, tools capability, server info, instructions, caching hints',
        $s === 200 && ($r['result']['resultType'] ?? '') === 'complete' && in_array('2026-07-28', $r['result']['supportedVersions'] ?? [], true)
        && isset($r['result']['capabilities']['tools']) && ($r['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'] ?? '') === 'freeitsm'
        && ($r['result']['instructions'] ?? '') !== '' && isset($r['result']['ttlMs']) && ($r['result']['cacheScope'] ?? '') === 'private', [$s, $r]);
    [$s, $r] = $modern('tools/list');
    $modernTools = array_column($r['result']['tools'] ?? [], 'name');
    ok('tools/list: the same tools, with resultType, ttlMs and cacheScope', $s === 200 && ($r['result']['resultType'] ?? '') === 'complete'
        && $modernTools === $legacyTools && isset($r['result']['ttlMs']) && ($r['result']['cacheScope'] ?? '') === 'private', [$s, count($modernTools)]);
    [$s, $r] = $modern('tools/call', ['name' => 'access_overview', 'arguments' => new stdClass()]);
    ok('tools/call: the answer as text, resultType complete, server info in _meta', $s === 200 && ($r['result']['resultType'] ?? '') === 'complete'
        && isset($r['result']['content'][0]['text']) && ($r['result']['isError'] ?? null) === false && isset($r['result']['_meta']['io.modelcontextprotocol/serverInfo']), [$s, $r]);
    [$s, $r] = $modern('tools/call', ['name' => 'access_overview', 'arguments' => new stdClass()], ['Mcp-Name' => '=?base64?' . base64_encode('access_overview') . '?=']);
    ok('a base64-encoded Mcp-Name is decoded before comparing', $s === 200 && isset($r['result']), [$s, $r]);

    echo "\nModern refusals\n";
    [$s, $r] = $modern('tools/list', [], ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]);
    ok('no clientCapabilities: 400, -32602', $s === 400 && ($r['error']['code'] ?? 0) === -32602, [$s, $r]);
    [$s, $r] = $modern('tools/list', [], ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '1900-01-01', 'io.modelcontextprotocol/clientCapabilities' => new stdClass()], 'MCP-Protocol-Version' => '1900-01-01']);
    ok('an unknown version: 400, -32022, naming what is supported', $s === 400 && ($r['error']['code'] ?? 0) === -32022
        && in_array('2026-07-28', $r['error']['data']['supported'] ?? [], true) && ($r['error']['data']['requested'] ?? '') === '1900-01-01', [$s, $r]);
    [$s, $r] = $modern('tools/list', [], ['MCP-Protocol-Version' => '2025-06-18']);
    ok('MCP-Protocol-Version header not matching the body: 400, -32020', $s === 400 && ($r['error']['code'] ?? 0) === -32020, [$s, $r]);
    [$s, $r] = $modern('tools/list', [], ['Mcp-Method' => null]);
    ok('no Mcp-Method header: 400, -32020', $s === 400 && ($r['error']['code'] ?? 0) === -32020, [$s, $r]);
    [$s, $r] = $modern('tools/call', ['name' => 'access_overview', 'arguments' => new stdClass()], ['Mcp-Name' => 'my_tickets']);
    ok('Mcp-Name not matching the tool called: 400, -32020', $s === 400 && ($r['error']['code'] ?? 0) === -32020, [$s, $r]);
    [$s, $r] = $modern('initialize');
    ok('initialize with modern _meta: not found (404, -32601)', $s === 404 && ($r['error']['code'] ?? 0) === -32601, [$s, $r]);
    [$s, $r] = $modern('ping');
    ok('ping (removed in 2026-07-28): not found', $s === 404 && ($r['error']['code'] ?? 0) === -32601, [$s, $r]);
    [$s, $r] = $modern('tools/call', ['name' => 'no_such_tool', 'arguments' => new stdClass()]);
    ok('an unknown tool: -32602', ($r['error']['code'] ?? 0) === -32602, [$s, $r]);

    echo "\nA legacy version named in _meta\n";
    [$s, $r] = $post(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2025-06-18', 'io.modelcontextprotocol/clientCapabilities' => new stdClass()]]]);
    ok('is served the legacy way, not refused', $s === 200 && !isset($r['result']['resultType']) && count($r['result']['tools'] ?? []) > 5, [$s, $r]);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (['api_key_activity', 'api_request_log'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE api_key_id = $keyId"); } catch (Throwable $e) {} }
    $conn->exec("DELETE FROM api_keys WHERE id = $keyId");
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
