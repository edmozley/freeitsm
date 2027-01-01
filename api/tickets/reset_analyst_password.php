<?php
/**
 * API Endpoint: Reset an analyst's password
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php'; // System admins only (issue #34)
require_once '../../includes/functions.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// Get POST data
$data = json_decode(file_get_contents('php://input'), true);

if (!$data || !isset($data['id']) || !isset($data['password'])) {
    echo json_encode(['success' => false, 'error' => 'Invalid request data']);
    exit;
}

$id = (int)$data['id'];
$password = $data['password'];

// Validation
require_once __DIR__ . '/../../includes/password_policy.php';   // the one rule for a new password
if ($why = passwordPolicyError((string)$password)) {
    echo json_encode(['success' => false, 'error' => $why]);
    exit;
}

try {
    $conn = connectToDatabase();

    // Check if analyst exists
    $checkSql = "SELECT id FROM analysts WHERE id = ?";
    $checkStmt = $conn->prepare($checkSql);
    $checkStmt->execute([$id]);
    if (!$checkStmt->fetch()) {
        echo json_encode(['success' => false, 'error' => 'Analyst not found']);
        exit;
    }

    // Update password
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    $sql = "UPDATE analysts SET password_hash = ?, last_modified_datetime = UTC_TIMESTAMP() WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->execute([$passwordHash, $id]);
    // A reset by an administrator is often because the account was misused: AI apps connected by
    // signing in (MCP sign-in) stop too. (Their own change and "forgot password" do it through
    // password_changed_datetime - mcpOAuthBeforePasswordChange().)
    require_once __DIR__ . '/../../includes/mcp_oauth.php';
    mcpOAuthEndAllFor($conn, (int)$id, (int)($_SESSION['analyst_id'] ?? 0), 'password_reset_by_admin');
    // ...and so does every browser they are signed in on, kept signed in or trusted on.
    require_once __DIR__ . '/../../includes/credentials_changed.php';
    credentialsChanged($conn, 'analyst', (int)$id, false);

    echo json_encode(['success' => true, 'message' => 'Password reset successfully']);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

?>
