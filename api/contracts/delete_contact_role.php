<?php
/**
 * API Endpoint: Delete a contact role (discussion #603). The contacts that had it lose it
 * (contact_role_links cascade) - nothing else changes.
 *
 * @input  id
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
requireModuleAccessJson('contracts');
requireCapabilityJson(Cap::CONTRACTS_CONTACT_ROLES);   // Contracts settings tab - see docs/design/rbac.md

try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($data['id'] ?? 0);
    if (!$id) throw new Exception('ID is required');
    $conn = connectToDatabase();
    $conn->prepare("DELETE FROM contact_role_links WHERE role_id = ?")->execute([$id]);
    $conn->prepare("DELETE FROM contact_roles WHERE id = ?")->execute([$id]);
    echo json_encode(['success' => true]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
