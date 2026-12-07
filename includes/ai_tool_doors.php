<?php
/**
 * Which tools FreeITSM's own AI doors may use - Talk and Warbot (MCP expansion
 * design, wiki MCP-Expansion-Design: "System -> AI -> Tools").
 *
 * Talk and Warbot pass every answer through the AI provider an administrator set
 * up for the install. A team may be happy for ticket counts to go there but not a
 * person's phone number, so each tool can be allowed or not per door. MCP is not
 * here: an MCP key's client brings its own AI, and its ticks live on the key.
 *
 * Default: a tool is allowed unless its definition is marked 'sensitive' (people's
 * details, ticket text) - sensitive tools start OFF, and so does a sensitive tool
 * added by a later release, so nothing new reaches a provider unannounced.
 *
 * Choices are stored as one system_settings row, `ai_door_tools`:
 *   {"talk": {"person_summary": true}, "warbot": {...}}
 * holding only the changes from the default. Written by System -> AI -> Tools.
 */

/** system_settings key holding the per-door choices. */
const AI_DOOR_TOOLS_SETTING = 'ai_door_tools';

/** The doors this page governs - both send answers to the install's own AI provider. */
const AI_DOORS = ['talk', 'warbot'];

/**
 * The stored choices, per door: ['talk' => ['tool' => bool], ...]. Empty on any error.
 * Read once per request (a Talk turn asks for every tool); aiDoorToolSave() refreshes it.
 * TRAP: anything else that writes the setting in the same request (a test) must call this
 * with $fresh = true afterwards, or the doors keep the choices read before the write.
 */
function aiDoorToolChoices(PDO $conn, bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute([AI_DOOR_TOOLS_SETTING]);
        $v = json_decode((string)$st->fetchColumn(), true);
        return $cache = (is_array($v) ? $v : []);
    } catch (Throwable) {
        return $cache = [];
    }
}

/**
 * May this door use this tool? The stored choice if there is one, else the default
 * (allowed unless sensitive).
 *
 * @param string $door  'talk' or 'warbot'
 * @param string $tool  the tool's name
 * @param array $def  the tool's definition (its 'sensitive' flag)
 */
function aiDoorToolAllowed(PDO $conn, string $door, string $tool, array $def): bool
{
    $choice = aiDoorToolChoices($conn)[$door][$tool] ?? null;
    return $choice === null ? empty($def['sensitive']) : (bool)$choice;
}

/**
 * Every tool, for System -> AI -> Tools: the shared tools (Talk) and Warbot's, one row
 * per name, from the same registries the doors read - a tool added in a release appears
 * here by itself.
 *
 * Each row: name, module, description (what the AI is told), sensitive, and per door
 * ['available' => bool, 'on' => bool, 'default' => bool]. Warbot is available only for
 * its own tools - a shared tool it does not have is not safe for a whole channel
 * (mcpWarbotToolMap()); Talk only for the shared ones.
 */
function aiDoorToolRows(PDO $conn): array
{
    require_once __DIR__ . '/warbot/tools.php';
    require_once __DIR__ . '/mcp/tools.php';
    $shared = mcpTools();
    $warbot = warbotTools();
    $choices = aiDoorToolChoices($conn, true);
    $rows = [];
    foreach (array_unique(array_merge(array_keys($shared), array_keys($warbot))) as $name) {
        $def = $shared[$name] ?? $warbot[$name];
        $module = $def['module'] ?? (mcpWarbotToolMap()[$name][0] ?? ($name === 'search_chat' ? 'war-room' : ''));
        $default = empty($def['sensitive']);
        $row = ['name' => $name, 'module' => (string)$module, 'description' => (string)($def['description'] ?? ''), 'sensitive' => !$default];
        foreach (AI_DOORS as $door) {
            $available = $door === 'talk' ? isset($shared[$name]) : isset($warbot[$name]);
            $choice = $choices[$door][$name] ?? null;
            $row[$door] = ['available' => $available, 'default' => $default, 'on' => $available && ($choice === null ? $default : (bool)$choice)];
        }
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Save the screen: $wanted = ['talk' => ['tool' => bool], 'warbot' => [...]], the ticks as
 * shown. Only differences from the default are stored, so a tool whose default a later
 * release changes follows the new default unless someone chose otherwise. Unknown tools
 * and doors a tool is not available on are ignored. Every change is written to
 * system_logs ('ai_door_tools'). Returns the changes: [[door, tool, on], ...].
 */
function aiDoorToolSave(PDO $conn, int $analystId, array $wanted): array
{
    $rows = aiDoorToolRows($conn);
    $old = aiDoorToolChoices($conn, true);
    $store = [];
    $changes = [];
    foreach ($rows as $r) {
        foreach (AI_DOORS as $door) {
            if (!$r[$door]['available']) continue;
            $name = $r['name'];
            $on = array_key_exists($name, (array)($wanted[$door] ?? [])) ? (bool)$wanted[$door][$name] : $r[$door]['on'];
            if ($on !== $r[$door]['default']) $store[$door][$name] = $on;
            if ($on !== $r[$door]['on']) $changes[] = [$door, $name, $on];
        }
    }
    $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
         ->execute([AI_DOOR_TOOLS_SETTING, json_encode((object)$store)]);
    if ($changes) {
        try {
            $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('ai_door_tools', ?, ?, UTC_TIMESTAMP())")
                 ->execute([$analystId, json_encode(['changes' => array_map(fn($c) => ['door' => $c[0], 'tool' => $c[1], 'on' => $c[2]], $changes)])]);
        } catch (Throwable $e) {
            error_log('[ai_door_tools] could not log: ' . $e->getMessage());
        }
    }
    aiDoorToolChoices($conn, true);
    return $changes;
}
