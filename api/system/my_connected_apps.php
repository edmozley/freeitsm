<?php
/**
 * Preferences -> Connected apps (MCP-OAuth-Design): the AI apps this analyst has connected by
 * signing in, and ending one. Only ever the caller's own connections.
 *
 * GET  -> { success, ready, connections }
 * POST { action: 'end', grant } -> ends one of the caller's own connections
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/mcp_oauth.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
$analystId = (int)$_SESSION['analyst_id'];

try {
    $conn = connectToDatabase();
    if (!mcpOAuthReady($conn)) { echo json_encode(['success' => true, 'ready' => false, 'connections' => []]); exit; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        // TRAP: $onlyAnalyst = the caller - nobody ends someone else's connection from here.
        $ok = ($in['action'] ?? '') === 'end' && mcpOAuthRevokeGrant($conn, (string)($in['grant'] ?? ''), $analystId, $analystId);
        echo json_encode(['success' => $ok, 'error' => $ok ? null : 'That connection was not found.']);
        exit;
    }
    echo json_encode(['success' => true, 'ready' => true, 'connections' => mcpOAuthConnections($conn, $analystId)]);
} catch (Throwable $e) {
    error_log('my connected apps: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load your connected apps.']);
}
