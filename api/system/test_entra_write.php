<?php
/**
 * API: check the Directory writes app registration (GH #505), with the values on the form.
 *
 * POST { provider_id, graph_tenant_id?, graph_write_client_id?, graph_write_client_secret? }
 *
 * Asks Microsoft for a token for the writes app and reads which application
 * permissions it carries. Changes nothing - in FreeITSM or in Entra.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/encryption.php';
require_once '../../includes/access_entra.php';

csrfRequireWriteMethod();
header('Content-Type: application/json');

$data = json_decode(file_get_contents('php://input'), true) ?: [];

try {
    $conn = connectToDatabase();
    if (!accessEntraWriteColumnsReady($conn)) {
        echo json_encode(['success' => false, 'error' => 'Run Database Verification (System -> Database) first.']);
        exit;
    }
    $s = $conn->prepare("SELECT * FROM auth_providers WHERE id = ? AND protocol = 'oidc'");
    $s->execute([(int)($data['provider_id'] ?? 0)]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    // Entra only: the stored secret goes to Microsoft, and another provider's must not.
    if (!$row || !entraIsEntraIssuer((string)$row['issuer_url'])) {
        echo json_encode(['success' => false, 'error' => 'Provider not found']);
        exit;
    }
    // The form's values over the stored ones; a blank or masked secret means the stored one.
    if (array_key_exists('graph_tenant_id', $data)) $row['graph_tenant_id'] = trim((string)$data['graph_tenant_id']);
    if (array_key_exists('graph_write_client_id', $data)) {
        $newId = trim((string)$data['graph_write_client_id']);
        if (strcasecmp($newId, trim((string)$row['graph_write_client_id'])) !== 0) $row['graph_write_client_secret'] = '';
        $row['graph_write_client_id'] = $newId;
    }
    $secret = (string)($data['graph_write_client_secret'] ?? '');
    if (!isMaskedNoChangeValue($secret)) $row['graph_write_client_secret'] = encryptValue($secret);

    $r = accessEntraWriteTest($row);
    echo json_encode(['success' => $r['ok'], 'message' => ($r['ok'] ? '✓ ' : '✗ ') . $r['message']]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => entraErrorForAdmin($e, 'test_entra_write')]);
}
