<?php
/**
 * API: Knowledge -> Settings -> AI -> Rules the assistant must follow (GH #525).
 *
 * GET  -> { success, rules, max }
 * POST { rules } -> { success, rules }  (needs the Knowledge AI capability, like the rest of the panel)
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/knowledge/ai_rules.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('knowledge');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCapabilityJson(Cap::KNOWLEDGE_AI);
}

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        echo json_encode(['success' => true, 'rules' => knowledgeAiRulesSave($conn, (string)($in['rules'] ?? ''))]);
        exit;
    }
    echo json_encode(['success' => true, 'rules' => knowledgeAiRules($conn), 'max' => KNOWLEDGE_AI_RULES_MAX]);
} catch (Throwable $e) {
    error_log('knowledge ai_rules: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The rules could not be saved.']);
}
