<?php
/**
 * MCP sign-in (MCP-OAuth-Design): what every api/oauth/ endpoint shares. These are called by
 * AI apps, often from another origin - so CORS is open, OPTIONS answers at once, and nothing
 * here uses the login cookie (CSRF-exempt in includes/csrf.php; PKCE protects the exchange).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/mcp_oauth.php';

ini_set('display_errors', '0');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, MCP-Protocol-Version');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

/** Send a JSON body with a status, then stop. */
function oauthJson(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
