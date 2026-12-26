<?php
/**
 * "Import profile photos" on a directory connection (discussion #545):
 * System -> Authentication -> a Microsoft 365 (Entra) or Active Directory / LDAP connection.
 *
 * POST { provider_id, import_photos: 0|1 }
 *
 * Its own endpoint, like save_ldap_access.php, so the connection's save - which rebuilds
 * every column - never has to know about it. The tick saves the moment it changes.
 * The photos arrive with the next live directory import (includes/entra_sync.php,
 * includes/directory_sync.php); includes/person_photos.php decides what they may replace.
 * System administrators only.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');
$fail = function (string $m) { echo json_encode(['success' => false, 'error' => $m]); exit; };
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('POST only');
csrfRequireWriteMethod();
try {
    $conn = connectToDatabase();
    try {
        $conn->query('SELECT import_photos FROM auth_providers LIMIT 0');
    } catch (Throwable $e) {
        $fail('Run Database Verification (System -> Database) first.');
    }
    $d = json_decode((string)file_get_contents('php://input'), true) ?: [];
    // Only the two kinds that import people from a directory carry photos.
    $st = $conn->prepare("SELECT id FROM auth_providers WHERE id = ? AND protocol IN ('oidc', 'ldap')");
    $st->execute([(int)($d['provider_id'] ?? 0)]);
    $id = (int)$st->fetchColumn();
    if ($id <= 0) $fail('That connection was not found.');
    $conn->prepare('UPDATE auth_providers SET import_photos = ? WHERE id = ?')->execute([!empty($d['import_photos']) ? 1 : 0, $id]);
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('save_provider_photos: ' . $e->getMessage());
    $fail('Could not save - nothing has been changed.');
}
