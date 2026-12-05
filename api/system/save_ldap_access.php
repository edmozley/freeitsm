<?php
/**
 * An Active Directory connection's settings for access services (GH #505 stage 2):
 * System -> Authentication -> (the LDAP connection) -> Groups & access.
 *
 * POST { provider_id, ldap_import_groups, ldap_import_group_filter, ldap_write_enabled,
 *        ldap_write_bind_dn, ldap_write_bind_password }   - a blank password keeps the stored one
 *
 * Its own endpoint, like Entra's Directory writes (save_entra_sync.php), so the
 * connection's save - which rebuilds every column - never has to know about it.
 * Turning writes on is refused on an unencrypted connection: a membership change
 * would cross the network in clear text. System administrators only.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/encryption.php';
require_once '../../includes/access_ldap.php';

header('Content-Type: application/json');
$fail = function (string $m) { echo json_encode(['success' => false, 'error' => $m]); exit; };
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('POST only');
csrfRequireWriteMethod();
try {
    $conn = connectToDatabase();
    if (!accessLdapColumnsReady($conn)) $fail('Run Database Verification first.');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $st = $conn->prepare("SELECT * FROM auth_providers WHERE id = ? AND protocol = 'ldap'");
    $st->execute([(int)($d['provider_id'] ?? 0)]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) $fail('That Active Directory connection was not found.');
    $write = !empty($d['ldap_write_enabled']) ? 1 : 0;
    if ($write && !in_array($p['ldap_encryption'] ?? '', ['ldaps', 'starttls'], true)) {
        $fail('Changing group membership needs an encrypted connection: set Encryption to LDAPS or StartTLS on the Connection tab first.');
    }
    $filter = trim((string)($d['ldap_import_group_filter'] ?? ''));
    if ($filter !== '' && ($filter[0] !== '(' || substr($filter, -1) !== ')')) $fail('The group filter must be an LDAP filter in brackets, e.g. (objectClass=group).');
    $dn = trim((string)($d['ldap_write_bind_dn'] ?? ''));
    $pw = (string)($d['ldap_write_bind_password'] ?? '');
    $sets = ['ldap_import_groups = ?', 'ldap_import_group_filter = ?', 'ldap_write_enabled = ?', 'ldap_write_bind_dn = ?'];
    $args = [!empty($d['ldap_import_groups']) ? 1 : 0, $filter !== '' ? mb_substr($filter, 0, 500) : null, $write, $dn !== '' ? mb_substr($dn, 0, 255) : null];
    if ($dn === '') { $sets[] = 'ldap_write_bind_password = NULL'; }
    elseif ($pw !== '') { $sets[] = 'ldap_write_bind_password = ?'; $args[] = encryptValue($pw); }
    $args[] = (int)$p['id'];
    $conn->prepare('UPDATE auth_providers SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
    $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('directory_writes', ?, ?, UTC_TIMESTAMP())")
         ->execute([(int)($_SESSION['analyst_id'] ?? 0) ?: null, json_encode(['provider' => (int)$p['id'], 'import_groups' => $args[0], 'writes' => $write, 'write_account' => $dn !== ''])]);
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('save_ldap_access: ' . $e->getMessage());
    $fail('Could not save - nothing has been changed.');
}
