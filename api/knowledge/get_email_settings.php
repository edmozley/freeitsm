<?php
/**
 * API Endpoint: Get knowledge email settings
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/encryption.php';

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('knowledge');

try {
    $conn = connectToDatabase();

    // Get all knowledge email settings
    $sql = "SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'knowledge_email_%'";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Convert to settings object with cleaned keys
    // Remove 'knowledge_email_' prefix, then rename 'method' to 'email_method' to match JavaScript expectations
    $settings = [];
    foreach ($rows as $row) {
        $key = str_replace('knowledge_email_', '', $row['setting_key']);
        // Method needs to be returned as email_method to match JavaScript expectations
        if ($key === 'method') {
            $key = 'email_method';
        }
        // ⚠️ Never hand a secret back to the browser. This returned the SMTP password
        // verbatim — plaintext before the wider secret rule, ciphertext after it, and
        // wrong either way: one leaked the password into a settings screen, the other
        // showed the administrator "ENC:…" and invited them to save it back. Masked
        // here, and save_email_settings.php ignores the mask when it comes back.
        if (isEncryptedSettingKey($row['setting_key'])) {
            try {
                $settings[$key] = maskSecret(decryptValue($row['setting_value']));
            } catch (Exception $e) {
                $settings[$key] = '';
            }
            continue;
        }
        $settings[$key] = $row['setting_value'];
    }

    // Also check if AI API key is set (return masked indicator, not the actual key)
    $aiSql = "SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_ai_api_key'";
    $aiStmt = $conn->prepare($aiSql);
    $aiStmt->execute();
    $aiRow = $aiStmt->fetch(PDO::FETCH_ASSOC);
    if ($aiRow && !empty($aiRow['setting_value'])) {
        $decrypted = decryptValue($aiRow['setting_value']);
        $settings['ai_api_key'] = '****' . substr($decrypted, -4);
    }

    // The embeddings key: api/knowledge/embedding_settings.php (GH #449).

    // Get recycle bin retention setting
    $recycleSql = "SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_recycle_bin_days'";
    $recycleStmt = $conn->prepare($recycleSql);
    $recycleStmt->execute();
    $recycleRow = $recycleStmt->fetch(PDO::FETCH_ASSOC);
    $settings['recycle_bin_days'] = $recycleRow ? (int)$recycleRow['setting_value'] : 30;

    echo json_encode(['success' => true, 'settings' => $settings]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

?>
