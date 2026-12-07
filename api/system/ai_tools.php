<?php
/**
 * System -> AI -> Tools (MCP expansion Wave 1; includes/ai_tool_doors.php): which tools
 * Talk and Warbot may use, since both send the answers to the install's own AI provider.
 *
 * POST {"action": "save", "talk": {"tool": bool, ...}, "warbot": {"tool": bool, ...}}
 *      The ticks as shown. Only differences from the default are stored; each change is
 *      written to system_logs ('ai_door_tools'). Returns {success, changed, rows}.
 * GET  -> {success, rows} (aiDoorToolRows()).
 *
 * Administrators only, like every System endpoint. MCP is not here: an MCP key's client
 * brings its own AI, and its ticks live on the key (System -> API).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/ai_tool_doors.php';

header('Content-Type: application/json');

try {
    $conn = connectToDatabase();
    $changed = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') !== 'save') throw new InvalidArgumentException('Unknown action.');
        $wanted = [];
        foreach (AI_DOORS as $door) {
            foreach ((array)($in[$door] ?? []) as $tool => $on) {
                if (is_string($tool) && preg_match('/^[a-z0-9_]{1,64}$/', $tool)) $wanted[$door][$tool] = (bool)$on;
            }
        }
        $changed = count(aiDoorToolSave($conn, (int)$_SESSION['analyst_id'], $wanted));
    }
    echo json_encode(['success' => true, 'changed' => $changed, 'rows' => aiDoorToolRows($conn)]);
} catch (Throwable $e) {
    error_log('[system/ai_tools] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Something went wrong.']);
}
