<?php
/**
 * API: Watchtower Dashboard (Extension) — API-key-authenticated endpoint
 * GET — Returns attention items from every module in a single response
 * Used by the FreeITSM Watchtower browser extension
 */
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/watchtower_queries.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, OPTIONS');

// Handle CORS preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// Retrieve the Authorization header (case-insensitive)
// --------------------------------------------------
$headers = function_exists('getallheaders') ? getallheaders() : [];

$authKey = null;
foreach ($headers as $key => $value) {
    if (strtolower($key) === 'authorization') {
        $authKey = $value;
        break;
    }
}

if (!$authKey) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authorization key missing']);
    exit;
}

// --------------------------------------------------
// Validate API key and retrieve key details
// --------------------------------------------------
try {
    $conn = connectToDatabase();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

// A personal key (Connect / Preferences) or, for a grace period, an old Software key that no
// inventory agent has used - includes/extension_keys.php decides, on every request.
require_once '../../includes/extension_keys.php';
try {
    $auth = extAuthenticate($conn, (string)$authKey);
} catch (Throwable $e) {
    error_log('[watchtower/get_dashboard_ext] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to validate API key']);
    exit;
}
if (!$auth['ok']) {
    http_response_code($auth['code']);
    echo json_encode(['success' => false, 'error' => $auth['error']]);
    exit;
}
$apiKeyRow = ['analyst_id' => $auth['analyst_id']];
$apikeyId = (int)($auth['rate_id'] ?? 0);

// --------------------------------------------------
// Rate limiting — 60 requests per minute per key
// --------------------------------------------------
$rateLimitMax = 60;

// Check for configurable limit in system_settings
try {
    $settingStmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'api_rate_limit_per_minute'");
    $settingStmt->execute();
    $settingVal = $settingStmt->fetchColumn();
    if ($settingVal !== false && is_numeric($settingVal)) {
        $rateLimitMax = (int)$settingVal;
    }
} catch (PDOException $e) {
    // Use default if setting not found
}

$windowStart = date('Y-m-d H:i:00');

try {
    // A personal key is counted in extAuthenticate() (its own row); this counter is the old keys'.
    if ($apikeyId <= 0) throw new PDOException('personal key');
    // Increment counter for current window
    $stmt = $conn->prepare(
        "INSERT INTO api_rate_limits (apikey_id, request_count, window_start)
         VALUES (?, 1, ?)
         ON DUPLICATE KEY UPDATE request_count = request_count + 1"
    );
    $stmt->execute([$apikeyId, $windowStart]);

    // Read current count
    $stmt = $conn->prepare(
        "SELECT request_count FROM api_rate_limits WHERE apikey_id = ? AND window_start = ?"
    );
    $stmt->execute([$apikeyId, $windowStart]);
    $requestCount = (int)$stmt->fetchColumn();

    // Cleanup old windows (older than 5 minutes)
    $conn->exec("DELETE FROM api_rate_limits WHERE window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)");
} catch (PDOException $e) {
    // If rate limiting fails, allow the request through
    $requestCount = 0;
}

$remaining = max(0, $rateLimitMax - $requestCount);
$resetTime = strtotime($windowStart) + 60;

// Add rate limit headers to all responses
header('X-RateLimit-Limit: ' . $rateLimitMax);
header('X-RateLimit-Remaining: ' . $remaining);
header('X-RateLimit-Reset: ' . $resetTime);

if ($requestCount > $rateLimitMax) {
    http_response_code(429);
    header('Retry-After: ' . max(1, $resetTime - time()));
    echo json_encode([
        'success' => false,
        'error'   => 'Rate limit exceeded. Try again in ' . max(1, $resetTime - time()) . ' seconds.'
    ]);
    exit;
}

// --------------------------------------------------
// Fetch and return Watchtower data
// --------------------------------------------------
try {
    // Scope the Knowledge card to the company the key's owning analyst can see —
    // an external dashboard is no reason to widen it.
    // Whose work: a personal key may ask for mine / team / all (the extension's own setting,
    // Watchtower's #58 switch); an old shared key answers for everything, as it always did.
    require_once '../../includes/watchtower_settings.php';
    $scope = WT_SCOPE_ALL;
    if ($auth['kind'] === 'personal' && wtScopeIsValid((string)($_GET['scope'] ?? ''))) $scope = (string)$_GET['scope'];
    $data = getWatchtowerData($conn, (int)$auth['analyst_id'], $scope);
    // The extension's own cards (1.2.0+), in the reader's language - their Preferences
    // choice, else the browser's - from the same payload. An older extension ignores them.
    require_once '../../includes/i18n.php';
    require_once '../../includes/version.php';
    require_once '../../includes/watchtower_extension_cards.php';
    try {
        $lang = $conn->prepare("SELECT preference_value FROM user_preferences WHERE analyst_id = ? AND preference_key = 'interface_language' LIMIT 1");
        $lang->execute([(int)$auth['analyst_id']]);
        $loc = (string)$lang->fetchColumn();
        if ($loc !== '' && array_key_exists($loc, I18n::getSupportedLocales())) I18n::setLocale($loc);
        else I18n::initFromSession();
    } catch (Throwable $e) { /* English */ }
    $data['ext_cards'] = wtExtCards($conn, $data, $scope, (int)$auth['analyst_id']);
    $nameSt = $conn->prepare('SELECT full_name FROM analysts WHERE id = ?');
    $nameSt->execute([(int)$auth['analyst_id']]);
    // talk: whether to offer the Talk icon. It only opens FreeITSM's own Talk page (signed in
    // as usual) in a small window - the extension's key itself never asks Talk anything.
    require_once '../../includes/talk.php';
    $data['about'] = ['freeitsm_version' => defined('FREEITSM_VERSION') ? FREEITSM_VERSION : null, 'analyst' => (string)$nameSt->fetchColumn(), 'scope' => $scope,
                      'talk' => talkAllowed($conn, (int)$auth['analyst_id'])];
    // The notification bell (the same NotificationsService read as the header's bell). Only
    // for a PERSONAL key: an old shared key belongs to whoever made it, and their bell is
    // theirs alone - never shown to everyone sharing the key. Read-only: nothing is marked read.
    if ($auth['kind'] === 'personal') {
        try {
            require_once '../../includes/services/notifications.php';
            $data['bell'] = [
                'labels' => [
                    'title' => t('common.notifications.title'),
                    'unread' => t('watchtower.bell.unread'),
                    'all_read' => t('watchtower.bell.all_read'),
                    'empty' => t('watchtower.bell.empty'),
                    'note' => t('watchtower.bell.note'),
                    'now' => t('common.notifications.just_now'),
                    'minutes' => t('common.notifications.minutes'),
                    'hours' => t('common.notifications.hours'),
                ],
                'unread' => NotificationsService::unreadCount($conn, (int)$auth['analyst_id']),
                'items'  => array_map(fn($n) => [
                    'title'  => wtExtText((string)$n['title']),
                    'body'   => mb_substr(wtExtText(wtExtBellBody($n)), 0, 240),
                    'ref'    => (string)($n['entity_ref'] ?? ''),
                    'link'   => $n['link'] ?: null,
                    'when'   => $n['updated_datetime'] ?: $n['created_datetime'],
                    'unread' => !$n['is_read'],
                    'count'  => (int)$n['event_count'],
                ], NotificationsService::listFor($conn, (int)$auth['analyst_id'], 20)),
            ];
        } catch (Throwable $e) {
            error_log('[watchtower/get_dashboard_ext] bell: ' . $e->getMessage());
        }
    }
    $data['key_kind'] = $auth['kind'];
    $data['scope'] = $scope;
    if ($auth['until'] !== null) $data['legacy_key_until'] = $auth['until'];

    echo json_encode(array_merge(
        ['success' => true, 'generated_at' => gmdate('Y-m-d\TH:i:s\Z')],
        $data
    ));
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to retrieve dashboard data']);
}
