<?php
/**
 * API: Change own password
 * POST - Validates current password and updates to new password
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// An account that signs in through SSO or a directory never uses its FreeITSM password
// (includes/password_managed_elsewhere.php), so changing it here would change nothing that
// signs anyone in - refused, with the same words My Account shows.
// TRAP: except when must_change_password is set. The SSO callback still sends a flagged
// account to auth/force_password_change.php, which posts here; refusing would leave that
// person with no way past the gate. (Only the default admin account is ever flagged.)
require_once __DIR__ . '/../../includes/password_managed_elsewhere.php';
try {
    $__pmConn = connectToDatabase();
    $__pm = passwordManagedElsewhere($__pmConn, 'analyst', (int)$_SESSION['analyst_id']);
    if ($__pm !== null) {
        $__flag = 0;
        try {
            $__f = $__pmConn->prepare("SELECT must_change_password FROM analysts WHERE id = ?");
            $__f->execute([(int)$_SESSION['analyst_id']]);
            $__flag = (int)$__f->fetchColumn();
        } catch (Throwable $__e) { /* no column yet: nobody is flagged */ }
        if ($__flag !== 1) {
            require_once __DIR__ . '/../../includes/i18n.php';
            I18n::initFromSession();
            echo json_encode(['success' => false, 'managed_elsewhere' => $__pm,
                              'error' => t('common.password_modal.managed_' . $__pm)]);
            exit;
        }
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

require_once __DIR__ . '/../../includes/password_policy.php';   // the one rule for a new password
if ($why = passwordPolicyError($newPassword)) {
    echo json_encode(['success' => false, 'error' => $why]);
    exit;
}

if ($newPassword !== $confirmPassword) {
    echo json_encode(['success' => false, 'error' => 'New passwords do not match']);
    exit;
}

try {
    $conn = connectToDatabase();
    $analystId = $_SESSION['analyst_id'];
    require_once __DIR__ . '/../../includes/password_recheck.php';   // wrong answers counted per account
    if ($m = passwordRecheckBlockedMinutes($conn, 'analyst', (int)$analystId)) { echo json_encode(passwordRecheckRefusal($m)); exit; }

    // Verify current password
    $sql = "SELECT password_hash FROM analysts WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->execute([$analystId]);
    $analyst = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$analyst || !password_verify($currentPassword, $analyst['password_hash'])) {
        passwordRecheckFailed($conn, 'analyst', (int)$analystId);
        echo json_encode(['success' => false, 'error' => 'Current password is incorrect']);
        exit;
    }
    passwordRecheckPassed($conn, 'analyst', (int)$analystId);
    // Only now, with the current password proved: checked any earlier, "must be
    // different" would tell someone holding the session whether a guess was it.
    if ($why = passwordPolicyError($newPassword, $analyst['password_hash'])) {
        echo json_encode(['success' => false, 'error' => $why]);
        exit;
    }

    // Update password and track change datetime
    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    try {
        $updateSql = "UPDATE analysts SET password_hash = ?, last_modified_datetime = UTC_TIMESTAMP(), password_changed_datetime = UTC_TIMESTAMP() WHERE id = ?";
        $updateStmt = $conn->prepare($updateSql);
        $updateStmt->execute([$newHash, $analystId]);
    } catch (Exception $colEx) {
        // Fallback if password_changed_datetime column doesn't exist yet
        $updateSql = "UPDATE analysts SET password_hash = ?, last_modified_datetime = UTC_TIMESTAMP() WHERE id = ?";
        $updateStmt = $conn->prepare($updateSql);
        $updateStmt->execute([$newHash, $analystId]);
    }

    // Clear password expired flag if set
    unset($_SESSION['password_expired']);

    // ...and clear the account-level "must change" flag, which is what the seeded
    // admin account carries. Guarded: an install that has not run Database Verify
    // since this shipped has no such column, and a change_password that fataled
    // because of it would be worse than the problem.
    try {
        $conn->prepare("UPDATE analysts SET must_change_password = 0 WHERE id = ?")->execute([$analystId]);
    } catch (Exception $mcEx) {
        // column not migrated yet — nothing to clear
    }

    // Changing a password is often somebody's response to thinking they have been
    // compromised. Without rotating the id here, the session an attacker already
    // holds survives the very action taken to shut them out.
    sessionPromoteToAuthenticated(false);   // same person: keep the CSRF token

    // ...and everywhere else this account is signed in, kept signed in, trusted to skip
    // the code, or has a reset link waiting, stops working (this browser stays in).
    require_once __DIR__ . '/../../includes/credentials_changed.php';
    credentialsChanged($conn, 'analyst', (int)$analystId, true);

    echo json_encode(['success' => true, 'message' => 'Password changed successfully']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
