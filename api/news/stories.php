<?php
/**
 * API: News stories (wiki News-Design, stage 1). Thin over NewsService, which does every check
 * that matters (Write and Publish, the companies a limited analyst may aim at, pictures that
 * belong to their story).
 *
 *   GET  ?action=list[&state=&topic_id=&q=]   the stories this analyst may see
 *   GET  ?action=get&id=N                     one, with blocks, audience and what they may do
 *   GET  ?action=dashboard                    the Dashboard's numbers and lists
 *   GET  ?action=options                      topics, templates, companies, groups, settings, can_write / can_publish
 *   GET  ?action=readers&id=N                 who has read it, confirmed it, and not yet
 *   GET  ?action=people&q=                    People for the people spotlight block
 *   POST {action: save, story: {...}}         create (no id) or update; returns the id
 *        {action: publish|withdraw|delete, id}
 *        {action: save_template, id, name, description}   a template from this story's blocks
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
    $aid = (int)$_SESSION['analyst_id'];
    $ctx = ActorContext::fromSession($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = $_GET['action'] ?? 'list';
        switch ($action) {
            case 'list':
                $out = ['stories' => NewsService::listFor($conn, $aid, ['state' => $_GET['state'] ?? '', 'topic_id' => (int)($_GET['topic_id'] ?? 0), 'q' => $_GET['q'] ?? ''])];
                break;
            case 'get':
                $out = ['story' => NewsService::get($conn, $aid, (int)($_GET['id'] ?? 0))];
                break;
            case 'dashboard':
                $out = NewsService::dashboard($conn, $aid);
                break;
            case 'options':
                $out = ['topics' => NewsService::topics($conn, true), 'templates' => NewsService::templates($conn, true),
                        'companies' => NewsService::companyChoices($conn, $aid), 'groups' => NewsService::groupChoices($conn),
                        'limited' => NewsService::aimScope($conn, $aid) !== null, 'settings' => NewsService::settings($conn),
                        'can_write' => NewsService::canWrite($conn, $aid), 'can_publish' => NewsService::canPublish($conn, $aid)];
                break;
            case 'readers':
                $out = NewsService::readers($conn, $aid, (int)($_GET['id'] ?? 0));
                break;
            case 'people':
                $out = ['people' => NewsService::personChoices($conn, (string)($_GET['q'] ?? ''))];
                break;
            default:
                throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
        }
        echo json_encode(['success' => true] + $out);
        exit;
    }

    csrfRequireWriteMethod();
    requireModuleWriteJson('news');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($in['id'] ?? 0);
    switch ($in['action'] ?? '') {
        case 'save':
            $out = ['id' => NewsService::save($conn, $ctx, (array)($in['story'] ?? []))];
            $out['story'] = NewsService::get($conn, $aid, $out['id']);
            break;
        case 'publish':
            $out = ['story' => NewsService::publish($conn, $ctx, $id)];
            break;
        case 'withdraw':
            NewsService::withdraw($conn, $ctx, $id);
            $out = ['story' => NewsService::get($conn, $aid, $id)];
            break;
        case 'delete':
            NewsService::delete($conn, $ctx, $id);
            $out = [];
            break;
        case 'save_template':
            requireCapabilityJson(Cap::NEWS_TEMPLATES, $conn);
            $story = NewsService::get($conn, $aid, $id);
            $out = ['template_id' => NewsService::saveTemplate($conn, $ctx, [
                'name' => $in['name'] ?? '', 'description' => $in['description'] ?? '', 'blocks' => $story['blocks'],
                'options' => ['pinned' => $story['is_pinned'], 'confirm' => $story['confirm_required']]])];
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/news/stories.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
