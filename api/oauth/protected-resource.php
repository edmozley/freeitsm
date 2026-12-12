<?php
/**
 * MCP sign-in: the protected resource metadata (RFC 9728) for the MCP endpoint - which
 * authorization server issues its tokens. The MCP endpoint's 401 points here
 * (WWW-Authenticate: Bearer resource_metadata="..."); also at
 * /.well-known/oauth-protected-resource/api/mcp for an install at the site root.
 */
require_once __DIR__ . '/common.php';

$conn = connectToDatabase();
if (!mcpOAuthEnabled($conn)) oauthJson(404, ['error' => 'not_found', 'error_description' => 'MCP sign-in is switched off on this install.']);
oauthJson(200, [
    // ?form=bare: the app used .../api/mcp without the slash (see api/mcp/index.php).
    'resource'                 => ($_GET['form'] ?? '') === 'bare' ? rtrim(mcpOAuthResource(), '/') : mcpOAuthResource(),
    'authorization_servers'    => [mcpOAuthIssuer()],
    'scopes_supported'         => mcpOAuthAllowedScopes($conn),
    'bearer_methods_supported' => ['header'],
    'resource_name'            => 'FreeITSM MCP server',
    'resource_documentation'   => 'https://github.com/edmozley/freeitsm/wiki/MCP-Server',
]);
