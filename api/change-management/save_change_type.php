<?php
/**
 * API Endpoint: Save change type (create or update)
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('changes');
requireCapabilityJson(Cap::CHANGES_TYPES);   // Change management settings tab — see docs/design/rbac.md

try {
    $data = json_decode(file_get_contents('php://input'), true);

    $id            = $data['id'] ?? null;
    $name          = trim($data['name'] ?? '');
    $colour        = trim($data['colour'] ?? '');
    $is_default    = !empty($data['is_default']) ? 1 : 0;
    $display_order = (int)($data['display_order'] ?? 0);
    $is_active     = !empty($data['is_active']) ? 1 : 0;
    // How it is approved (#180): review (the CAB or the approver decides first) or
    // emergency (may go ahead; decided afterwards). Nothing becomes pre-authorised by
    // its type - that only comes from an approved template.
    $approval_route = (string)($data['approval_route'] ?? 'review');
    if (!in_array($approval_route, ['review', 'emergency'], true)) {
        throw new Exception('Unknown approval route');
    }

    if ($name === '') {
        throw new Exception('Name is required');
    }
    if ($colour !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $colour)) {
        throw new Exception('Colour must be a #rrggbb hex code');
    }

    $conn = connectToDatabase();
    $conn->beginTransaction();

    if ($is_default) {
        $clearSql = "UPDATE change_types SET is_default = 0";
        if ($id) $clearSql .= " WHERE id <> " . (int)$id;
        $conn->exec($clearSql);
    }

    if ($id) {
        $sql = "UPDATE change_types
                   SET name = ?, colour = ?, approval_route = ?, is_default = ?, display_order = ?, is_active = ?
                 WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$name, $colour ?: null, $approval_route, $is_default, $display_order, $is_active, $id]);
    } else {
        $sql = "INSERT INTO change_types (name, colour, approval_route, is_default, display_order, is_active)
                VALUES (?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$name, $colour ?: null, $approval_route, $is_default, $display_order, $is_active]);
    }

    // GH #652: the type's completion checks - only when the dialog sent them (it does once the
    // column exists), cleaned to known items and levels; all Off is stored as NULL.
    require_once __DIR__ . '/../../includes/changes/completion_checks.php';
    if (array_key_exists('completion_checks', $data) && changeCompletionReady($conn)) {
        $rules = changeCompletionClean(is_array($data['completion_checks']) ? $data['completion_checks'] : []);
        $typeId = $id ? (int)$id : (int)$conn->lastInsertId();
        $conn->prepare('UPDATE change_types SET completion_checks = ? WHERE id = ?')
             ->execute([$rules ? json_encode($rules) : null, $typeId]);
    }

    $hasDefault = (int) $conn->query("SELECT COUNT(*) FROM change_types WHERE is_default = 1")->fetchColumn();
    if ($hasDefault === 0) {
        $conn->exec("UPDATE change_types SET is_default = 1 ORDER BY display_order, id LIMIT 1");
    }

    $conn->commit();
    wf_emit('change_type', $id ? 'updated' : 'created', $id ? (int)$id : (int)$conn->lastInsertId(), $name);
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
