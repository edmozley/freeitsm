<?php
/**
 * System -> API -> MCP sign-in (MCP-OAuth-Design): the settings, the apps, everyone's connections.
 *
 * GET  -> { success, ready, https, settings, scopes, mcp_url, clients, connections }
 * POST { action: 'save', settings }                     -> saves (checked; HTTPS needed to switch on)
 * POST { action: 'add_app', name, redirect_uris }       -> { client_id }
 * POST { action: 'approve'|'unapprove'|'block'|'unblock'|'delete', id } -> an app
 * POST { action: 'end', grant }                         -> ends a connection
 *
 * Administrators only (admin_api_guard). Every change is in the system log (type mcp_oauth).
 */
session_start(['read_and_close' => true]);
require_once '../../../config.php';
require_once '../../../includes/admin_api_guard.php'; // System admins only
require_once '../../../includes/functions.php';
require_once '../../../includes/mcp_oauth.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
$analystId = (int)$_SESSION['analyst_id'];

try {
    $conn = connectToDatabase();
    if (!mcpOAuthReady($conn)) { echo json_encode(['success' => true, 'ready' => false]); exit; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $out = ['success' => true];
        switch ((string)($in['action'] ?? '')) {
            case 'save':      mcpOAuthSaveSettings($conn, (array)($in['settings'] ?? []), $analystId); break;
            case 'add_app':   $out['client_id'] = mcpOAuthAddClient($conn, (string)($in['name'] ?? ''), (array)($in['redirect_uris'] ?? []), $analystId); break;
            case 'approve': case 'unapprove': case 'block': case 'unblock': case 'delete':
                mcpOAuthSetClient($conn, (int)($in['id'] ?? 0), (string)$in['action'], $analystId); break;
            case 'end':       mcpOAuthRevokeGrant($conn, (string)($in['grant'] ?? ''), null, $analystId); break;
            default:          throw new InvalidArgumentException('Unknown action.');
        }
        echo json_encode($out);
        exit;
    }
    echo json_encode([
        'success' => true, 'ready' => true, 'https' => mcpOAuthHttpsOk(),
        'settings' => mcpOAuthSettings($conn), 'scopes' => array_keys(MCP_OAUTH_SCOPES), 'mcp_url' => mcpOAuthResource(),
        'clients' => mcpOAuthClients($conn), 'connections' => mcpOAuthConnections($conn, null),
    ]);
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('mcp signin admin: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load MCP sign-in.']);
}
