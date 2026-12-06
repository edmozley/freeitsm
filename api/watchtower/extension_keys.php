<?php
/**
 * The signed-in analyst's own browser extension connections (includes/extension_keys.php).
 *
 * GET  -> {success, may_connect, policy, keys: [{id, label, hint, created, last_used}]}
 * POST {"action": "connect", "label": "..."} -> {success, key}   the key, shown/handed over ONCE
 * POST {"action": "revoke", "id": n}          -> {success}         one of the analyst's own
 *
 * Used by watchtower/connect.php (Allow) and Preferences -> Browser extension. Only the
 * analyst's own keys; an administrator's list is api/system/browser_extension.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/extension_keys.php';
require_once '../../includes/i18n.php';
I18n::initFromSession();

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
$me = (int)$_SESSION['analyst_id'];
// Only a Watchtower user can have a connection (extMayConnect() asks the same) - so only they get here.
requireModuleAccessJson('watchtower');

try {
    $conn = connectToDatabase();
    if (!extKeysReady($conn)) {
        echo json_encode(['success' => false, 'not_ready' => true, 'error' => 'Run Database Verification first (System -> Database Verification).']);
        exit;
    }
    $out = ['success' => true];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $action = (string)($in['action'] ?? '');
        if ($action === 'connect') {
            if (!extMayConnect($conn, $me)) {
                echo json_encode(['success' => false, 'not_allowed' => true, 'error' => t('watchtower.extension.not_allowed')]);
                exit;
            }
            $out['key'] = extCreateKey($conn, $me, (string)($in['label'] ?? ''));
        } elseif ($action === 'revoke') {
            $out['revoked'] = extRevokeKey($conn, (int)($in['id'] ?? 0), $me, $me);
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    }
    $out['may_connect'] = extMayConnect($conn, $me);
    $out['policy'] = extPolicy($conn);
    $out['keys'] = array_map(fn($k) => ['id' => (int)$k['id'], 'label' => $k['label'], 'hint' => $k['key_hint'],
                                        'created' => $k['created_datetime'], 'last_used' => $k['last_used_datetime']], extKeysList($conn, $me));
    echo json_encode($out);
} catch (Throwable $e) {
    error_log('[watchtower/extension_keys] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Something went wrong.']);
}
