<?php
/**
 * System -> Browser extension (includes/extension_keys.php): who may connect, the connected
 * browsers, and the old shared keys still in use.
 *
 * GET  -> {success, policy, legacy: {count, last_used, until}, analysts: [{id, name, username,
 *          on, watchtower}], keys: [{id, analyst, label, hint, created, last_used}]}
 * POST {"action": "save", "policy": "anyone|allowed|nobody", "analysts": [ids]}
 *      Saves the policy and exactly who is allowed (every active analyst not listed is off).
 * POST {"action": "revoke", "id": n}   removes anyone's connection
 *
 * Administrators only, like every System endpoint. Changes are written to system_logs.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/extension_keys.php';

header('Content-Type: application/json');

function browserExtensionState(PDO $conn): array
{
    [$n, $last] = extLegacyInUse($conn);
    $analysts = $conn->query("SELECT id, full_name, username, extension_access FROM analysts WHERE COALESCE(is_active, 1) = 1 ORDER BY full_name, username")->fetchAll(PDO::FETCH_ASSOC);
    return [
        'success'  => true,
        'policy'   => extPolicy($conn),
        'legacy'   => ['count' => $n, 'last_used' => $last, 'until' => $n ? extLegacyDeadline($conn) : extSetting($conn, EXT_LEGACY_UNTIL_SETTING)],
        'analysts' => array_map(fn($a) => ['id' => (int)$a['id'], 'name' => (string)$a['full_name'], 'username' => (string)$a['username'],
                                           'on' => (bool)$a['extension_access'], 'watchtower' => analystCanAccessModule($conn, (int)$a['id'], 'watchtower')], $analysts),
        'keys'     => array_map(fn($k) => ['id' => (int)$k['id'], 'analyst' => $k['analyst_name'], 'label' => $k['label'], 'hint' => $k['key_hint'],
                                           'created' => $k['created_datetime'], 'last_used' => $k['last_used_datetime']], extKeysList($conn)),
    ];
}

try {
    $conn = connectToDatabase();
    if (!extKeysReady($conn)) {
        echo json_encode(['success' => false, 'not_ready' => true, 'error' => 'Run Database Verification first (System -> Database Verification).']);
        exit;
    }
    $me = (int)$_SESSION['analyst_id'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $action = (string)($in['action'] ?? '');
        if ($action === 'save') {
            $policy = in_array($in['policy'] ?? '', EXT_POLICIES, true) ? (string)$in['policy'] : 'allowed';
            $ids = array_values(array_filter(array_map('intval', (array)($in['analysts'] ?? [])), fn($i) => $i > 0));
            $before = [extPolicy($conn), $conn->query('SELECT id FROM analysts WHERE extension_access = 1')->fetchAll(PDO::FETCH_COLUMN)];
            $conn->beginTransaction();
            extSetSetting($conn, EXT_POLICY_SETTING, $policy);
            $conn->exec('UPDATE analysts SET extension_access = 0 WHERE extension_access = 1');
            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $conn->prepare("UPDATE analysts SET extension_access = 1 WHERE id IN ($ph) AND COALESCE(is_active, 1) = 1")->execute($ids);
            }
            $conn->commit();
            extLog($conn, 'extension_policy', $me, ['policy_before' => $before[0], 'policy' => $policy,
                   'allowed_before' => array_map('intval', $before[1]), 'allowed' => $ids]);
        } elseif ($action === 'revoke') {
            extRevokeKey($conn, (int)($in['id'] ?? 0), null, $me);
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    }
    echo json_encode(browserExtensionState($conn));
} catch (Throwable $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    error_log('[system/browser_extension] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Something went wrong.']);
}
