<?php
/**
 * MCP sign-in: the token endpoint - authorization_code (with PKCE) and refresh_token (rotated,
 * single use). Public clients: no secret. All the rules are in mcpOAuthToken() (includes/mcp_oauth.php).
 */
require_once __DIR__ . '/common.php';

csrfRequireWriteMethod();
$conn = connectToDatabase();
// Form-encoded, as OAuth says; a JSON body is accepted too, because some clients send one.
$p = $_POST;
if (!$p) { $j = json_decode((string)file_get_contents('php://input'), true); if (is_array($j)) $p = $j; }
[$status, $body] = mcpOAuthToken($conn, array_map(fn($v) => is_scalar($v) ? (string)$v : '', $p));
if ($status === 401) header('WWW-Authenticate: Bearer error="invalid_client"');
oauthJson($status, $body);
