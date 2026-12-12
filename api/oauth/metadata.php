<?php
/**
 * MCP sign-in: the authorization server's metadata (RFC 8414), also served at
 * api/oauth/.well-known/oauth-authorization-server and .well-known/openid-configuration
 * (.htaccess), and - for an install at the site root - at /.well-known/oauth-authorization-server/api/oauth.
 * 404 while sign-in is switched off, so an install that has not chosen it advertises nothing.
 */
require_once __DIR__ . '/common.php';

$conn = connectToDatabase();
if (!mcpOAuthEnabled($conn)) oauthJson(404, ['error' => 'not_found', 'error_description' => 'MCP sign-in is switched off on this install.']);
$base = mcpOAuthBase();
oauthJson(200, [
    'issuer'                                => mcpOAuthIssuer(),
    'authorization_endpoint'                => $base . 'oauth/authorize.php',
    'token_endpoint'                        => $base . 'api/oauth/token.php',
    'revocation_endpoint'                   => $base . 'api/oauth/revoke.php',
    'response_types_supported'              => ['code'],
    'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
    'code_challenge_methods_supported'      => ['S256'],
    'token_endpoint_auth_methods_supported' => ['none'],
    'revocation_endpoint_auth_methods_supported' => ['none'],
    'scopes_supported'                      => mcpOAuthAllowedScopes($conn),
    'client_id_metadata_document_supported' => true,
    'authorization_response_iss_parameter_supported' => true,
    'service_documentation'                 => 'https://github.com/edmozley/freeitsm/wiki/MCP-Server',
]);
