<?php
/**
 * API: News -> Settings (wiki News-Design, stage 1). General, Topics and Templates, each saved
 * under the SAME capability as its tab (news/settings/manifest.php) - the only way these are
 * written; the manifest declares no setting_keys.
 *
 *   GET  ?action=all     general, topics, templates (in use and not); rss_key only with General
 *   POST {action: save_general | save_topic | save_template, item: {...}}
 *        {action: move, kind: topic|template, id, dir: -1|1}
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/news.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('news');

try {
    $conn = connectToDatabase();
    if (!NewsService::ready($conn)) {
        echo json_encode(['success' => false, 'error' => 'Run System -> Database Verification to set up News.', 'code' => 'schema_not_ready']);
        exit;
    }
    $ctx = ActorContext::fromSession($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $general = NewsService::settings($conn);
        // The RSS feed's key is a secret: only for someone who may change General.
        if (analystHasCapability($conn, (int)$_SESSION['analyst_id'], Cap::NEWS_GENERAL)) $general['rss_key'] = NewsService::rssKey($conn);
        echo json_encode(['success' => true, 'general' => $general, 'topics' => NewsService::topics($conn), 'templates' => NewsService::templates($conn)]);
        exit;
    }

    csrfRequireWriteMethod();
    requireModuleWriteJson('news');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $item = (array)($in['item'] ?? []);
    switch ($in['action'] ?? '') {
        case 'save_general':
            requireCapabilityJson(Cap::NEWS_GENERAL, $conn);
            $out = ['general' => NewsService::saveSettings($conn, $ctx, $item) + ['rss_key' => NewsService::rssKey($conn)]];
            break;
        case 'save_topic':
            requireCapabilityJson(Cap::NEWS_TOPICS, $conn);
            $out = ['id' => NewsService::saveTopic($conn, $ctx, $item)];
            break;
        case 'save_template':
            // The tab edits a template's name, description, options and In use - never its
            // blocks (those come from a story: Save as template), so blocks are not passed on.
            requireCapabilityJson(Cap::NEWS_TEMPLATES, $conn);
            unset($item['blocks']);
            $out = ['id' => NewsService::saveTemplate($conn, $ctx, $item)];
            break;
        case 'move':
            $kind = ($in['kind'] ?? '') === 'template' ? 'template' : 'topic';
            if ($kind === 'template') requireCapabilityJson(Cap::NEWS_TEMPLATES, $conn);
            else requireCapabilityJson(Cap::NEWS_TOPICS, $conn);
            NewsService::move($conn, $kind, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $out = [];
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/news/settings.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
