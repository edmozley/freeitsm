<?php
/**
 * API: Verify MFA setup
 * POST - Verifies OTP code against pending secret, enables MFA if valid
 * Works for both analysts and self-service users via getMfaAuthContext()
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/totp.php';
require_once '../../includes/encryption.php';
require_once '../../includes/mfa_helpers.php';

header('Content-Type: application/json');

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

$ctx = getMfaAuthContext($_GET['ctx'] ?? null);
if (!$ctx) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// TRAP: while MFA is on, no new authenticator can be enrolled here. This step asks
// for no password, so it would let whoever holds the session swap the account's
// second factor for their own. Replacing it means turning MFA off first, which
// asks for the password (disable_mfa.php).
if (mfaCurrentlyEnabled($ctx)) {
    echo json_encode(['success' => false, 'error' => 'MFA is already on. To use a new authenticator, turn MFA off first (it asks for your password), then set it up again.']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$code = $input['code'] ?? '';

if (empty($code)) {
    echo json_encode(['success' => false, 'error' => 'Verification code is required']);
    exit;
}

if (!isset($_SESSION['pending_totp_secret'])) {
    echo json_encode(['success' => false, 'error' => 'No MFA setup in progress. Please start setup again.']);
    exit;
}

$secret = $_SESSION['pending_totp_secret'];

// Verify the code
if (!verifyTotpCode($secret, $code)) {
    echo json_encode(['success' => false, 'error' => 'Invalid verification code. Please try again.']);
    exit;
}

try {
    $conn = connectToDatabase();

    // Encrypt the secret before storing
    $encryptedSecret = encryptValue($secret);

    if ($ctx['type'] === 'analyst') {
        $sql = "UPDATE {$ctx['table']} SET totp_secret = ?, totp_enabled = 1, last_modified_datetime = UTC_TIMESTAMP() WHERE id = ?";
    } else {
        $sql = "UPDATE {$ctx['table']} SET totp_secret = ?, totp_enabled = 1 WHERE id = ?";
    }
    $stmt = $conn->prepare($sql);
    $stmt->execute([$encryptedSecret, $ctx['id']]);

    // Clear pending secret from session
    unset($_SESSION['pending_totp_secret']);
    require_once __DIR__ . '/../../includes/credentials_changed.php';   // devices trusted to skip the old factor
    secondFactorChanged($conn, $ctx['type'], (int)$ctx['id']);

    echo json_encode(['success' => true, 'message' => 'MFA has been enabled']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
