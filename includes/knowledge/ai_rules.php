<?php
/**
 * "Rules the assistant must follow" (GH #525, Ed's idea) - house rules a team types
 * once under Knowledge -> Settings -> AI, added to every Knowledge AI answer: the
 * web chat assistant and Ask AI. For example "Never suggest installing or
 * uninstalling software - offer to put the person through to the service desk."
 *
 * One setting, knowledge_ai_rules in system_settings, empty by default - so nothing
 * changes for an install until someone writes rules.
 *
 * Rules are a request to the model, not a guarantee. What must never happen is
 * enforced in code instead: the web chat's reply limit and the AI going quiet once a
 * person is asked for or joins (includes/webchat/handoff.php).
 */

const KNOWLEDGE_AI_RULES_KEY = 'knowledge_ai_rules';
const KNOWLEDGE_AI_RULES_MAX = 4000;

/** The rules as typed, or '' when none are set (or the settings table cannot be read). */
function knowledgeAiRules(PDO $conn): string
{
    try {
        $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $s->execute([KNOWLEDGE_AI_RULES_KEY]);
        return trim((string)$s->fetchColumn());
    } catch (Throwable $e) {
        return '';
    }
}

/** Saves the rules (trimmed, capped). An empty value removes them. */
function knowledgeAiRulesSave(PDO $conn, string $rules): string
{
    $rules = mb_substr(trim(str_replace("\r\n", "\n", $rules)), 0, KNOWLEDGE_AI_RULES_MAX);
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
         ->execute([KNOWLEDGE_AI_RULES_KEY, $rules]);
    return $rules;
}

/**
 * The rules as a block for the end of a system prompt, or '' when there are none.
 * Placed last and marked as overriding, because a later instruction wins with most models.
 */
function knowledgeAiRulesPrompt(PDO $conn): string
{
    $rules = knowledgeAiRules($conn);
    if ($rules === '') return '';
    return "\n\nRULES SET BY THE SERVICE DESK - follow every one of them, and when one conflicts with "
         . "anything else (including the articles), the rule wins:\n" . $rules . "\n";
}
