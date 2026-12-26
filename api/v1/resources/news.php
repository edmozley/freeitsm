<?php
/**
 * FreeITSM REST API v1 - News resource (wiki News-Design, stage 1).
 *
 * Every read and write goes through NewsService (includes/services/news.php), the code behind
 * the News screens and the portal, so a story written through the API follows the same rules:
 * blocks cleaned one by one (never free HTML), a picture must belong to its story, a published
 * story changed only by someone allowed to publish, and a story aimed only where its writer may.
 *
 * COMPANY SCOPE: the service is handed the key's ActorContext, so the key's own company list
 * narrows its analyst's (NewsService::aimScope - readerCompanyScope never widens). A story
 * aimed at companies outside it is a 404, never a 403, so ids cannot be probed. A key limited
 * to some companies may only aim a story at those companies, as a limited analyst may.
 *
 * PERMISSIONS: news read / create / update / delete, plus news PUBLISH for publishing and
 * withdrawing - its own action so a key made to draft stories can never put one live. As on
 * the screens, the key's analyst also needs "Write news stories" (Cap::NEWS_WRITE) to write
 * and "Publish news" (Cap::NEWS_PUBLISH) to publish, withdraw or change a published story -
 * the service checks both.
 *
 * Times: publish_at / expire_at go in and come out as UTC (ISO 8601, ...Z).
 */

require_once dirname(__DIR__, 3) . '/includes/service_context.php';
require_once dirname(__DIR__, 3) . '/includes/services/news.php';

/** 503 until Database Verification has added the tables. */
function apiNewsReady(PDO $conn): void {
    if (!NewsService::ready($conn)) {
        apiError(503, 'not_ready', 'News is not set up on this install yet: an administrator needs to run System > Database Verification.');
    }
}

/**
 * One story as the API returns it - a public contract, so the names are spelled out here.
 *
 * @param array $s  a row from NewsService::listFor() or get()
 */
function apiSerializeNewsStory(array $s, bool $full = false): array {
    $out = [
        'id'               => $s['id'],
        'title'            => $s['title'],
        'summary'          => $s['summary'],
        'state'            => $s['state'],
        'topic'            => $s['topic'],
        'is_pinned'        => $s['is_pinned'],
        'is_everyone'      => $s['is_everyone'],
        'company_count'    => $s['company_count'],
        'group_count'      => $s['group_count'],
        'confirm_required' => $s['confirm_required'],
        'confirm_by'       => $s['confirm_by'],
        'publish_at'       => apiIsoDate($s['publish_at_utc']),
        'expire_at'        => apiIsoDate($s['expire_at_utc']),
        'published_at'     => apiIsoDate($s['published_utc']),
        'reads'            => $s['reads'],
        'confirmed'        => $s['confirmed'],
        'author'           => $s['author'] !== '' ? $s['author'] : null,
        'created_at'       => apiIsoDate($s['created_utc']),
        'updated_at'       => apiIsoDate($s['updated_utc']),
    ];
    if ($full) {
        $out['audience'] = ['companies' => $s['audience']['companies'], 'groups' => $s['audience']['groups'], 'people' => $s['audience_size']];
        $out['blocks'] = $s['blocks'];
        $out['template_id'] = $s['template_id'];
        $out['can_edit'] = $s['can_edit'];
        $out['can_publish'] = $s['can_publish'];
    }
    return $out;
}

/**
 * The writable fields, in the names the service takes. Only what the body names is passed,
 * and NewsService::save() keeps everything it is not given - so a PATCH changes only those.
 */
function apiNewsStoryInput(array $body): array {
    $in = array_intersect_key($body, array_flip(['title', 'summary', 'topic_id', 'blocks', 'is_everyone', 'companies', 'groups',
        'is_pinned', 'confirm_required', 'confirm_by']));
    if (array_key_exists('publish_at', $body)) $in['publish_at_utc'] = $body['publish_at'];
    if (array_key_exists('expire_at', $body)) $in['expire_at_utc'] = $body['expire_at'];
    if (array_key_exists('blocks', $in) && !is_array($in['blocks'])) apiError(422, 'invalid_field', "'blocks' must be a list of {type, content} objects.");
    foreach (['companies', 'groups'] as $k) {
        if (array_key_exists($k, $in) && !is_array($in[$k])) apiError(422, 'invalid_field', "'$k' must be a list of ids.");
    }
    return $in;
}

/** The story, after a 404 check that comes before any permission or body check. */
function apiNewsLoad(PDO $conn, ActorContext $ctx, int $id): array {
    try {
        return NewsService::get($conn, $ctx, $id);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    return [];
}

// ---------------------------------------------------------------------------
// GET /news/stories
// ---------------------------------------------------------------------------
function apiNewsStoriesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $f = [];
    if (isset($_GET['q']) && $_GET['q'] !== '') $f['q'] = mb_substr((string)$_GET['q'], 0, 200);
    if (isset($_GET['topic_id']) && $_GET['topic_id'] !== '') $f['topic_id'] = (int)$_GET['topic_id'];
    if (isset($_GET['state']) && $_GET['state'] !== '') {
        $states = ['draft', 'scheduled', 'live', 'expired', 'withdrawn'];
        if (!in_array($_GET['state'], $states, true)) apiError(400, 'invalid_parameter', "'state' must be one of: " . implode(', ', $states) . '.');
        $f['state'] = (string)$_GET['state'];
    }
    $all = NewsService::listFor($conn, ActorContext::fromApiKey($apiKey), $f, 1000);
    [$page, $perPage, $offset] = apiPagination();
    $total = count($all);
    apiRespond(array_map('apiSerializeNewsStory', array_slice($all, $offset, $perPage)), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int)ceil($total / max(1, $perPage)),
    ]);
}

// ---------------------------------------------------------------------------
// GET /news/stories/{id}
// ---------------------------------------------------------------------------
function apiNewsStoriesGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    apiRespond(apiSerializeNewsStory(apiNewsLoad($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]), true));
}

// ---------------------------------------------------------------------------
// POST /news/stories   (a draft; template_id starts it from a template)
// ---------------------------------------------------------------------------
function apiNewsStoriesCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $in = apiNewsStoryInput($body);
    if (!empty($body['template_id'])) {
        // As the New story dialog does: the template's blocks and options, unless the body gives its own.
        try {
            $tpl = NewsService::template($conn, (int)$body['template_id']);
        } catch (ServiceError $e) {
            apiError(422, 'invalid_field', 'That template does not exist (GET /news/templates lists them).');
        }
        $in['template_id'] = $tpl['id'];
        if (!array_key_exists('blocks', $in)) $in['blocks'] = $tpl['blocks'];
        if (!array_key_exists('is_pinned', $in)) $in['is_pinned'] = $tpl['options']['pinned'];
        if (!array_key_exists('confirm_required', $in)) $in['confirm_required'] = $tpl['options']['confirm'];
    }
    try {
        $id = NewsService::save($conn, $ctx, $in);
        apiRespond(apiSerializeNewsStory(NewsService::get($conn, $ctx, $id), true), 201);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// PATCH /news/stories/{id}
// ---------------------------------------------------------------------------
function apiNewsStoriesUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiNewsLoad($conn, $ctx, $id);
    if (array_key_exists('template_id', $body)) apiError(422, 'invalid_field', "'template_id' is set when a story is created and cannot change.");
    try {
        NewsService::save($conn, $ctx, ['id' => $id] + apiNewsStoryInput($body));
        apiRespond(apiSerializeNewsStory(NewsService::get($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// DELETE /news/stories/{id}   (drafts and withdrawn stories only)
// ---------------------------------------------------------------------------
function apiNewsStoriesDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiNewsLoad($conn, $ctx, $id);
    try {
        NewsService::delete($conn, $ctx, $id);
        apiRespond(['id' => $id, 'deleted' => true]);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// POST /news/stories/{id}/publish, /withdraw
// ---------------------------------------------------------------------------
function apiNewsStoriesPublish(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiNewsLoad($conn, $ctx, $id);
    try {
        apiRespond(apiSerializeNewsStory(NewsService::publish($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

function apiNewsStoriesWithdraw(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiNewsLoad($conn, $ctx, $id);
    try {
        NewsService::withdraw($conn, $ctx, $id);
        apiRespond(apiSerializeNewsStory(NewsService::get($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// GET /news/stories/{id}/reads   who has read it, confirmed it, and (if it asks) not yet
// ---------------------------------------------------------------------------
function apiNewsStoriesReads(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiNewsLoad($conn, $ctx, $id);
    $limit = isset($_GET['limit']) ? max(1, min(1000, (int)$_GET['limit'])) : 200;
    try {
        $r = NewsService::readers($conn, $ctx, $id, $limit);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    apiRespond([
        'audience' => $r['audience'], 'reads' => $r['reads'], 'confirmed' => $r['confirmed'],
        'confirm_required' => $r['confirm_required'], 'waiting_count' => $r['waiting_count'],
        'read' => array_map(function ($p) {
            return ['user_id' => $p['user_id'], 'name' => $p['name'], 'email' => $p['email'],
                    'read_at' => apiIsoDate($p['read_utc']), 'confirmed_at' => apiIsoDate($p['confirmed_utc'])];
        }, $r['read']),
        'waiting' => $r['waiting'],
    ]);
}

// ---------------------------------------------------------------------------
// POST /news/stories/{id}/images   multipart: a file part named image
// GET  /news/stories/{id}/images/{image_id}/content
// ---------------------------------------------------------------------------
function apiNewsImagesCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiNewsLoad($conn, $ctx, $id);
    if (!isset($_FILES['image'])) apiError(422, 'missing_file', 'Send a multipart/form-data file part named image (PNG, JPEG, GIF or WebP, at most 5 MB).');
    try {
        $img = NewsService::storeImage($conn, $ctx, $id, $_FILES['image']);
        apiRespond(['id' => $img['id'], 'name' => $img['name'], 'story_id' => $id], 201);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

function apiNewsImagesContent(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    $id = (int)$params[0];
    apiNewsLoad($conn, ActorContext::fromApiKey($apiKey), $id);
    // TRAP: by id, and only a picture of THIS story - never by its stored name or path.
    $img = NewsService::imageFile($conn, (int)$params[1]);
    if (!$img || $img['story_id'] !== $id) apiError(404, 'not_found', 'Picture not found.');
    header('Content-Type: ' . $img['mime']);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($img['path']));
    header('Cache-Control: private, no-store');
    readfile($img['path']);
    exit;
}

// ---------------------------------------------------------------------------
// GET /news/topics, /news/templates, /news/templates/{id} - the lists to pick from
// ---------------------------------------------------------------------------
function apiNewsTopicsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    apiRespond(NewsService::topics($conn));
}

function apiSerializeNewsTemplate(array $t, bool $full = false): array {
    $out = ['id' => $t['id'], 'name' => $t['name'], 'description' => $t['description'], 'builtin_key' => $t['builtin_key'],
            'block_types' => $t['block_types'], 'options' => $t['options'], 'is_active' => $t['is_active'], 'display_order' => $t['display_order']];
    if ($full) $out['blocks'] = $t['blocks'];
    return $out;
}

function apiNewsTemplatesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    apiRespond(array_map('apiSerializeNewsTemplate', NewsService::templates($conn)));
}

function apiNewsTemplatesGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNewsReady($conn);
    try {
        apiRespond(apiSerializeNewsTemplate(NewsService::template($conn, (int)$params[0]), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}
