<?php
/**
 * System -> Trust Center (includes/trust_center.php): who may open the page.
 *
 * GET  ?action=settings                         the setting, and the active analysts to choose from
 * POST {"action":"save", access, people:[ids]}  access: admins | named | all
 *
 * Administrators only, like every System endpoint - the people allowed to READ the page
 * cannot change who else may. Every change is written to system_logs ('trust_center_access').
 * The page's facts are drawn server-side by system/trust-center/index.php; there is no
 * endpoint that hands them out.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/trust_center.php';
I18n::initFromSession();
header('Content-Type: application/json');

$action = (string)($_GET['action'] ?? ($_SERVER['REQUEST_METHOD'] === 'POST' ? 'save' : 'settings'));
try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    $settings = trustCenterSettings($conn);

    if ($action === 'settings') {
        $analysts = [];
        foreach ($conn->query('SELECT id, full_name, username, is_admin FROM analysts WHERE is_active = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $analysts[] = ['id' => (int)$a['id'], 'name' => $a['full_name'], 'username' => $a['username'],
                           'admin' => (int)$a['is_admin'] === 1, 'on' => in_array((int)$a['id'], $settings['people'], true)];
        }
        echo json_encode(['success' => true, 'access' => $settings['access'], 'people' => $settings['people'], 'analysts' => $analysts]);
        exit;
    }

    if ($action === 'save') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $access = (string)($in['access'] ?? '');
        if (!in_array($access, TRUST_CENTER_ACCESS_CHOICES, true)) throw new InvalidArgumentException(t('system.trust.bad_choice'));
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['people'] ?? [])), function ($i) { return $i > 0; })));
        if ($ids) {   // only analysts that exist
            $st = $conn->prepare('SELECT id FROM analysts WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            sort($ids);
        }
        $new = ['trust_center_access' => $access, 'trust_center_people' => json_encode($ids)];
        $old = ['trust_center_access' => $settings['access'], 'trust_center_people' => json_encode($settings['people'])];
        $up = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($new as $k => $v) $up->execute([$k, $v]);
        $changes = [];
        foreach ($new as $k => $v) if ($old[$k] !== $v) $changes[$k] = ['from' => $old[$k], 'to' => $v];
        if ($changes) {
            $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('trust_center_access', ?, ?, UTC_TIMESTAMP())")
                 ->execute([$me, json_encode($changes)]);
        }
        echo json_encode(['success' => true, 'changed' => count($changes)]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[api/system/trust_center] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => t('system.trust.save_failed')]);
}
