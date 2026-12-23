<?php
/**
 * API Endpoint: Save a contact role (create or update) - discussion #603.
 *
 * @input  id, name (required, up to 60), description, display_order, is_active
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/contact_roles.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('contracts');
requireCapabilityJson(Cap::CONTRACTS_CONTACT_ROLES);   // Contracts settings tab - see docs/design/rbac.md

try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($data['id'] ?? 0);
    $name = trim((string)($data['name'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $order = (int)($data['display_order'] ?? 0);
    $active = !array_key_exists('is_active', $data) || !empty($data['is_active']) ? 1 : 0;
    if ($name === '' || mb_strlen($name) > 60) throw new Exception('A role needs a name of up to 60 characters');
    if (mb_strlen($description) > 255) throw new Exception('The description is up to 255 characters');

    $conn = connectToDatabase();
    if (!contactRolesReady($conn)) throw new Exception('Run System -> Database Verification first');
    if ($id) {
        $conn->prepare("UPDATE contact_roles SET name = ?, description = ?, display_order = ?, is_active = ? WHERE id = ?")
             ->execute([$name, $description !== '' ? $description : null, $order, $active, $id]);
    } else {
        $conn->prepare("INSERT INTO contact_roles (name, description, display_order, is_active) VALUES (?, ?, ?, ?)")
             ->execute([$name, $description !== '' ? $description : null, $order, $active]);
    }
    echo json_encode(['success' => true]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
