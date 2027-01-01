<?php
/**
 * API Endpoint: Get system settings
 *
 * TRAP: the WHOLE table only for an administrator or someone with System. Everybody else
 *   reaches this from one module's settings page, and gets that module's keys and no
 *   more (SYSTEM_SETTINGS_READABLE below). It used to hand any analyst with Tickets,
 *   Assets or Software every setting of the install - integration accounts, addresses,
 *   the security policy - decrypted. A new key a module's settings page reads here must
 *   be added to that module's list, or the page shows its default.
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
// The settings pages of Assets, Software, Tickets and System read through here.
requireAnyModuleAccessJson(['assets', 'software', 'tickets', 'system']);

/** What each module's settings page reads from here: exact keys, or a prefix ending in '*'. */
const SYSTEM_SETTINGS_READABLE = [
    'assets'   => ['asset_*', 'vcenter_*', 'vm_assets_*', 'consumables_*'],
    'software' => ['software_*'],
    'tickets'  => ['ticket_category_picker', 'workflow_category_match', 'ticket_portal_field_answers', 'ticket_portal_field_ask'],
];

try {
    $conn = connectToDatabase();

    $sql = "SELECT setting_key, setting_value FROM system_settings";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Who may have which keys (see the TRAP at the top).
    $analystId = (int)$_SESSION['analyst_id'];
    $everything = analystIsAdmin($conn, $analystId) || analystCanAccessModule($conn, $analystId, 'system');
    $patterns = [];
    if (!$everything) {
        foreach (SYSTEM_SETTINGS_READABLE as $module => $keys) {
            if (analystCanAccessModule($conn, $analystId, $module)) $patterns = array_merge($patterns, $keys);
        }
    }
    $readable = function (string $key) use ($everything, $patterns): bool {
        if ($everything) return true;
        foreach ($patterns as $p) {
            if (substr($p, -1) === '*' ? strncmp($key, substr($p, 0, -1), strlen($p) - 1) === 0 : $key === $p) return true;
        }
        return false;
    };

    // Convert to key-value object, decrypting sensitive values, then masking
    // any true secrets so plaintext credentials never leave the server.
    $settings = [];
    foreach ($rows as $row) {
        if (!$readable((string)$row['setting_key'])) continue;
        $value = $row['setting_value'];
        // A secret by NAME (*_password, *_secret, *_token, *_api_key) that is not on
        // the mask list is never sent at all. Encryption is rule-based but masking is a
        // list, so without this csat_token_secret and the cron tokens - bearer
        // credentials for endpoints that need no sign-in - went out in plain text.
        // No page reads them from here (checked 2026-10-02).
        if (isSecretSettingName($row['setting_key']) && isEncryptedSettingKey($row['setting_key'])
            && !isMaskedSettingKey($row['setting_key'])) {
            continue;
        }
        if (isEncryptedSettingKey($row['setting_key'])) {
            $value = decryptValue($value);
        }
        if (isMaskedSettingKey($row['setting_key'])) {
            $value = maskSecret($value);
        }
        $settings[$row['setting_key']] = $value;
    }

    echo json_encode(['success' => true, 'settings' => $settings]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

?>
