<?php
/**
 * MCP sign-in: token revocation (RFC 7009). The connection the token belongs to ends. Always
 * 200 - the spec says an unknown token is not an error, and saying otherwise would let a caller
 * test whether a token exists.
 */
require_once __DIR__ . '/common.php';

csrfRequireWriteMethod();
$conn = connectToDatabase();
if (mcpOAuthReady($conn)) mcpOAuthRevokeToken($conn, (string)($_POST['token'] ?? ''));
http_response_code(200);
exit;
