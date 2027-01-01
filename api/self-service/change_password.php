<?php
/**
 * API: Change password for self-service user
 * POST - Verifies current password and updates to new one
 */
// ⚠️ A PLAIN session_start(), deliberately — NOT ['read_and_close' => true].
// This endpoint rotates the session id at the end (see below), and read_and_close
// closes the session immediately: session_status() drops back to PHP_SESSION_NONE,
// so sessionPromoteToAuthenticated() hits its `!== PHP_SESSION_ACTIVE` early return
// and does nothing at all. Silently — that branch has no log line, and
// session_regenerate_id() would have returned false anyway. The whole point of
// rotating here is that a portal user changing their password to evict a session
// thief actually evicts them; with the session closed it evicted nobody.
// api/myaccount/change_password.php, the analyst twin, always did this correctly.
// Reported by Erlend Volden, who proved the premise in a container rather than
// reading it — and the shipped test passed throughout, because it searched the
// source for the call rather than checking the session id changed.
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['ss_user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

// A portal user who signs in through SSO or a directory never uses their FreeITSM password
// (includes/password_managed_elsewhere.php - a CardDAV-linked contact still does, and may
// change it): refused, with the same words My Account shows.
require_once __DIR__ . '/../../includes/password_managed_elsewhere.php';
try {
    $__pm = passwordManagedElsewhere(connectToDatabase(), 'user', (int)$_SESSION['ss_user_id']);
    if ($__pm !== null) {
        require_once __DIR__ . '/../../includes/i18n.php';
        I18n::initFromSession();
        echo json_encode(['success' => false, 'managed_elsewhere' => $__pm,
                          'error' => t('self-service.account.pw_managed_' . $__pm)]);
        exit;
    }
} catch (Throwable $__e) { /* no database here: the checks below fail as before */ }

$input = json_decode(file_get_contents('php://input'), true);
$currentPassword = $input['current_password'] ?? '';
$newPassword = $input['new_password'] ?? '';
$confirmPassword = $input['confirm_password'] ?? '';

if (empty($currentPassword) || empty($newPassword) || empty($confirmPassword)) {
    echo json_encode(['success' => false, 'error' => 'All fields are required']);
    exit;
}

if ($newPassword !== $confirmPassword) {
    echo json_encode(['success' => false, 'error' => 'New passwords do not match']);
    exit;
}

require_once __DIR__ . '/../../includes/password_policy.php';   // the one rule for a new password
if ($why = passwordPolicyError($newPassword)) {
    echo json_encode(['success' => false, 'error' => $why]);
    exit;
}
if (strlen($newPassword) < 8) {
    echo json_encode(['success' => false, 'error' => 'Password must be at least 8 characters']);
    exit;
}

try {
    $conn = connectToDatabase();
    $userId = $_SESSION['ss_user_id'];
    require_once __DIR__ . '/../../includes/password_recheck.php';   // wrong answers counted per account
    if ($m = passwordRecheckBlockedMinutes($conn, 'user', (int)$userId)) { echo json_encode(passwordRecheckRefusal($m)); exit; }

    $stmt = $conn->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
        passwordRecheckFailed($conn, 'user', (int)$userId);
        echo json_encode(['success' => false, 'error' => 'Current password is incorrect']);
        exit;
    }
    passwordRecheckPassed($conn, 'user', (int)$userId);
    // Only now, with the current password proved: checked any earlier, "must be
    // different" would tell someone holding the session whether a guess was it.
    if ($why = passwordPolicyError($newPassword, $user['password_hash'])) {
        echo json_encode(['success' => false, 'error' => $why]);
        exit;
    }

    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);

    $updateStmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $updateStmt->execute([$newHash, $userId]);

    // Rotate the session id: a stolen session must not outlive the password change
    // made to end it. See includes/session_security.php.
    sessionPromoteToAuthenticated(false);   // same person: keep the CSRF token
    require_once __DIR__ . '/../../includes/credentials_changed.php';   // other ways in stop working
    credentialsChanged($conn, 'user', (int)$userId, true);

    echo json_encode(['success' => true, 'message' => 'Password changed successfully']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Failed to change password']);
}
