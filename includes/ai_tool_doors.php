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

/** The stored choices, per door: ['talk' => ['tool' => bool], ...]. Empty on any error. */
function aiDoorToolChoices(PDO $conn): array
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute([AI_DOOR_TOOLS_SETTING]);
        $v = json_decode((string)$st->fetchColumn(), true);
        return is_array($v) ? $v : [];
    } catch (Throwable) {
        return [];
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
