<?php
/**
 * API Endpoint: Get contact roles (discussion #603) - what a supplier's contact does for us.
 * Read by Contracts -> Settings -> Contact roles and by the contact's dialog (Contracts -> Contacts).
 *
 * @output {success, contact_roles: [{id, name, description, display_order, is_active, in_use}]}
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/contact_roles.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('contracts');

try {
    $conn = connectToDatabase();
    echo json_encode(['success' => true, 'contact_roles' => contactRolesList($conn)]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
