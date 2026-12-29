<?php
/**
 * API: Knowledge information classifications (GH #640).
 *
 *   GET                                   -> {on, ready, colours, classifications:[{id,name,colour,sort_order,is_active,article_count}]}
 *                                            any analyst with Knowledge (the editor and the list need the names)
 *   POST {action:'save', id?, name, colour, is_active?}  -> {id}       Knowledge -> Settings (manage Knowledge)
 *   POST {action:'delete', id}                            -> {}         refused while articles carry it
 *   POST {action:'order', ids:[...]}                      -> {}
 *   POST {action:'switch', on:bool}                       -> {}         "Use classifications"
 *
 * A classification is a label, never a permission - see includes/knowledge/classifications.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/knowledge/classifications.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('knowledge');

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['success' => true, 'ready' => kbClassReady($conn), 'on' => kbClassOn($conn),
            'colours' => KB_CLASS_COLOURS, 'classifications' => kbClassList($conn)]);
        exit;
    }
    csrfRequireWriteMethod();
    requireCapabilityJson(Cap::KNOWLEDGE_MANAGE);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ($in['action'] ?? '') {
        case 'save':
            echo json_encode(['success' => true, 'id' => kbClassSave($conn, $in)]);
            break;
        case 'delete':
            kbClassDelete($conn, (int)($in['id'] ?? 0));
            echo json_encode(['success' => true]);
            break;
        case 'order':
            kbClassOrder($conn, (array)($in['ids'] ?? []));
            echo json_encode(['success' => true]);
            break;
        case 'switch':
            if (!kbClassReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run System -> Database Verification first.');
            $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('knowledge_classification_on', ?)
                            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([!empty($in['on']) ? '1' : '0']);
            echo json_encode(['success' => true]);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Invalid action']);
    }
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    error_log('[knowledge/classifications] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not save the classification.']);
}
