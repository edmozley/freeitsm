<?php
/**
 * FreeITSM REST API v1 — knowledge resource (Knowledge Base).
 *
 * Mirrors the module's internal endpoints so an article touched via the API
 * is indistinguishable from one touched in the UI:
 *   - create/update mirror api/knowledge/knowledge_save.php: articles are
 *     created published unless explicitly staged by the caller, tags are
 *     get-or-created by name and re-linked as a set, "save as version" first
 *     snapshots the current row into knowledge_article_versions and bumps the
 *     version number, and — when the module's OpenAI key is configured — the
 *     search EMBEDDING is regenerated after the save (best-effort, silent on
 *     failure), so AI chat/vector search keeps working for API-written
 *     articles.
 *   - delete/restore/purge mirror the recycle-bin semantics
 *     (knowledge_delete.php / knowledge_archive.php): DELETE archives,
 *     restore un-archives, permanent delete only works on archived articles
 *     and cleans up orphaned tags; listing the bin runs the same retention
 *     auto-purge the UI runs when the bin is opened.
 *
 * Deliberate divergence from the UI, documented: GET /knowledge/articles/{id}
 * does NOT bump view_count unless ?count_view=true is passed — machine reads
 * (sync jobs, chatbots re-fetching) would otherwise inflate the stats the
 * review screens rely on.
 *
 * Articles carry a `company` (knowledge_articles.tenant_id; null = shared with
 * every company) and an `audience` (internal | customer | public). Lists are
 * scoped to the key's companies via apiKeyKnowledgeFilter() — NOT the generic
 * apiKeyTenantFilter(), because a NULL tenant_id here means "shared with all"
 * rather than "the Default company's"; see that function's docblock. Bodies are
 * TinyMCE HTML stored verbatim, exactly like the UI (no server-side
 * sanitisation exists in the product) — consumers render at their own risk,
 * and integrations should send trusted HTML only.
 *
 * Article WRITES (create/update/archive/restore/purge) are delegated to
 * KnowledgeService (includes/services/knowledge.php); the read handlers,
 * serializers + the bin's retention auto-purge stay here.
 */

require_once dirname(__DIR__, 3) . '/includes/service_context.php';
require_once dirname(__DIR__, 3) . '/includes/services/knowledge.php';
require_once dirname(__DIR__, 3) . '/includes/knowledge/classifications.php';   // GH #640
require_once dirname(__DIR__, 3) . '/includes/knowledge/audience.php';   // Audience:: used directly below
require_once dirname(__DIR__, 3) . '/includes/knowledge/visibility.php';

// ---------------------------------------------------------------------------
// Shared helpers
// ---------------------------------------------------------------------------

/** GH #640: an article's classification as {id, name}, or null (unclassified, or before Database Verification). */
function apiKnowledgeClassification(PDO $conn, $id): ?array {
    static $names = null;
    if ($id === null || $id === '' || !kbClassReady($conn)) return null;
    if ($names === null) $names = array_column(kbClassList($conn), 'name', 'id');
    return isset($names[(int)$id]) ? ['id' => (int)$id, 'name' => $names[(int)$id]] : null;
}

/** The SELECT for knowledge articles, with author, owner, archiver and company names. */
function apiKnowledgeSelect(): string {
    return "SELECT a.*,
                   au.full_name AS author_name,
                   ow.full_name AS owner_name,
                   ar.full_name AS archived_by_name,
                   tn.name AS tenant_name
            FROM knowledge_articles a
            LEFT JOIN analysts au ON au.id = a.author_id
            LEFT JOIN analysts ow ON ow.id = a.owner_id
            LEFT JOIN analysts ar ON ar.id = a.archived_by_id
            LEFT JOIN tenants tn ON tn.id = a.tenant_id";
}

/**
 * The names of an article's tags, alphabetically.
 *
 * @param int $articleId  the knowledge_articles id
 */
function apiKnowledgeTags(PDO $conn, int $articleId): array {
    $stmt = $conn->prepare(
        "SELECT t.name FROM knowledge_article_tags at
         JOIN knowledge_tags t ON t.id = at.tag_id
         WHERE at.article_id = ? ORDER BY t.name"
    );
    $stmt->execute([$articleId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Summary shape (lists) — preview instead of the full body. Detail adds body_html.
 *
 * @param array $r  the knowledge_articles row as apiKnowledgeSelect() loads it, with people and company names
 * @param bool $detail  true for the single-article shape (full body_html and has_embedding); false gives a 300-character preview
 */
function apiSerializeArticle(PDO $conn, array $r, bool $detail = false): array {
    $rel = function ($id, $name) {
        return $id === null ? null : ['id' => (int)$id, 'name' => $name];
    };
    $out = [
        'id'               => (int)$r['id'],
        'title'            => $r['title'],
        'tags'             => apiKnowledgeTags($conn, (int)$r['id']),
        'author'           => $rel($r['author_id'], $r['author_name']),
        'owner'            => $rel($r['owner_id'], $r['owner_name']),
        'version'          => (int)$r['version'],
        'view_count'       => (int)$r['view_count'],
        'next_review_date' => $r['next_review_date'],
        // Which company owns it (null = shared with all) and who may read it.
        'company'          => $rel($r['tenant_id'] ?? null, $r['tenant_name'] ?? null),
        'audience'         => $r['audience'] ?? Audience::INTERNAL,
        'tenant_id'        => isset($r['tenant_id']) ? (int)$r['tenant_id'] : null,
        'folder_id'        => isset($r['folder_id']) ? (int)$r['folder_id'] : null,
        'classification'   => apiKnowledgeClassification($conn, $r['classification_id'] ?? null),   // GH #640
        'is_published'     => (bool)$r['is_published'],
        'is_archived'      => (bool)$r['is_archived'],
        'created_at'       => apiIsoDate($r['created_datetime']),
        'modified_at'      => apiIsoDate($r['modified_datetime']),
    ];
    if ($detail) {
        $out['body_html'] = $r['body'];
        $out['revision'] = KnowledgeTransferService::revision($conn, 'article', (int)$r['id']);
        $out['has_embedding'] = $r['embedding'] !== null && $r['embedding'] !== '';
    } else {
        // Plain text with entities decoded, the same helper as the app (PR #255).
        require_once __DIR__ . '/../../../includes/knowledge/article_preview.php';
        $out['preview'] = knowledgeArticlePreview((string)$r['body'], 300);
    }
    if ((bool)$r['is_archived']) {
        $out['archived_at'] = apiIsoDate($r['archived_datetime']);
        $out['archived_by'] = $rel($r['archived_by_id'], $r['archived_by_name']);
    }
    return $out;
}

/**
 * Load an article by id, 404ing if it's gone.
 *
 * Pass $apiKey on a READ path and it also refuses an article belonging to a
 * company the key can't reach — reported as 404, not 403, so an id can't be used
 * to probe which articles exist elsewhere. The post-write callers omit it: the
 * service layer has already run the same check by then.
 *
 * @param int $articleId  the knowledge_articles id
 * @param ?array $apiKey  the calling API key on a read path; null skips the read check (post-write callers, already checked)
 */
function apiLoadArticle(PDO $conn, int $articleId, ?array $apiKey = null): array {
    $stmt = $conn->prepare(apiKnowledgeSelect() . " WHERE a.id = ?");
    $stmt->execute([$articleId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        apiError(404, 'not_found', 'Article not found.');
    }
    // lifecycle 'any' because this loader serves archived articles too (the
    // recycle-bin endpoints call it); the caller decides what state it wants.
    // Reported as 404, not 403, so an id cannot be used to probe which articles
    // exist elsewhere.
    if ($apiKey !== null
        && !knowledgeCanRead($conn, KnowledgeViewer::forApiKey($conn, $apiKey), $articleId, ['lifecycle' => 'any'])) {
        apiError(404, 'not_found', 'Article not found.');
    }
    return $row;
}

/** The recycle bin's retention auto-purge (mirrors knowledge_archive.php). */
function apiKnowledgePurgeExpired(PDO $conn): void {
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_recycle_bin_days'");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        $days = ($val !== false && is_numeric($val)) ? (int)$val : 30;
        if ($days <= 0) {
            return; // 0 = keep forever
        }
        // Children first (versions FK has no cascade; grown installs may lack FKs entirely).
        $expired = "SELECT id FROM knowledge_articles WHERE is_archived = 1 AND archived_datetime < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)";
        $ids = $conn->prepare($expired);
        $ids->execute([$days]);
        $idList = $ids->fetchAll(PDO::FETCH_COLUMN);
        if ($idList) {
            KnowledgeImageService::purgeArticles($conn, $idList);
            $placeholders = implode(',', array_fill(0, count($idList), '?'));
            $conn->prepare("DELETE FROM knowledge_article_versions WHERE article_id IN ($placeholders)")->execute($idList);
            $conn->prepare("DELETE FROM knowledge_article_tags WHERE article_id IN ($placeholders)")->execute($idList);
            try { $conn->prepare("DELETE FROM ticket_knowledge_articles WHERE article_id IN ($placeholders)")->execute($idList); } catch (PDOException $e) { if ((string)$e->getCode() !== '42S02') throw $e; }   // GH #467
            $conn->prepare("DELETE FROM knowledge_articles WHERE id IN ($placeholders)")->execute($idList);
            $conn->exec("DELETE FROM knowledge_tags WHERE id NOT IN (SELECT DISTINCT tag_id FROM knowledge_article_tags)");
        }
    } catch (Exception $e) { /* best-effort */ }
}

// ---------------------------------------------------------------------------
// GET /knowledge/articles
// ---------------------------------------------------------------------------
function apiKnowledgeArticlesList(PDO $conn, array $apiKey, array $params, array $body): void {
    $archived = (($_GET['archived'] ?? '') === 'true');
    if ($archived) {
        // Opening the bin runs the retention purge, exactly like the UI.
        apiKnowledgePurgeExpired($conn);
        $where = ['a.is_archived = 1'];
    } else {
        $where = ['(a.is_archived = 0 OR a.is_archived IS NULL)'];
        if (($_GET['include_unpublished'] ?? '') !== 'true') $where[] = 'a.is_published = 1';
    }
    $args = [];
    if (array_key_exists('folder_id', $_GET)) {
        if ($_GET['folder_id'] === 'root') {
            $where[] = 'a.folder_id IS NULL';
        } else {
            try { $folderId = KnowledgeTransferService::nullableId($_GET['folder_id'], 'folder_id'); }
            catch (ServiceError $e) { apiFailFromService($e); }
            $where[] = 'a.folder_id = ?';
            $args[] = $folderId;
        }
    }

    if (isset($_GET['q']) && trim($_GET['q']) !== '') {
        $where[] = '(a.title LIKE ? OR a.body LIKE ?)';
        $like = '%' . trim($_GET['q']) . '%';
        array_push($args, $like, $like);
    }
    if (isset($_GET['tag']) && trim($_GET['tag']) !== '') {
        $where[] = 'a.id IN (SELECT at.article_id FROM knowledge_article_tags at
                             JOIN knowledge_tags t ON t.id = at.tag_id WHERE t.name = ?)';
        $args[] = trim($_GET['tag']);
    }
    foreach (['author_id' => 'a.author_id', 'owner_id' => 'a.owner_id'] as $param => $col) {
        if (isset($_GET[$param]) && $_GET[$param] !== '') {
            $where[] = "$col = ?";
            $args[]  = (int)$_GET[$param];
        }
    }
    // Review-cycle filters — the same windows as the module's review screen.
    $review = trim($_GET['review'] ?? '');
    if ($review === 'overdue') {
        $where[] = 'a.next_review_date < DATE(UTC_TIMESTAMP())';
    } elseif ($review === 'upcoming') {
        $where[] = 'a.next_review_date >= DATE(UTC_TIMESTAMP()) AND a.next_review_date <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY)';
    } elseif ($review === 'none') {
        $where[] = 'a.next_review_date IS NULL';
    } elseif ($review !== '') {
        apiError(400, 'invalid_parameter', "'review' must be overdue, upcoming or none.");
    }
    if (isset($_GET['modified_since']) && $_GET['modified_since'] !== '') {
        $where[] = 'a.modified_datetime >= ?';
        $args[]  = apiParseDate($_GET['modified_since'], 'modified_since');
    }
    // Filter by owning company. '' / 'shared' selects the shared ones.
    if (isset($_GET['company']) && $_GET['company'] !== '') {
        if ($_GET['company'] === 'shared') {
            $where[] = 'a.tenant_id IS NULL';
        } else {
            $companyId = (int)$_GET['company'];
            if (!apiKeyCanAccessTenant($conn, $apiKey, $companyId)) {
                apiError(403, 'forbidden', 'Your API key does not have access to that company.');
            }
            $where[] = 'a.tenant_id = ?';
            $args[]  = $companyId;
        }
    }
    if (isset($_GET['audience']) && $_GET['audience'] !== '') {
        if (!Audience::isValid($_GET['audience'])) {
            apiError(400, 'invalid_parameter', "'audience' must be one of: " . implode(', ', Audience::all()) . '.');
        }
        $where[] = 'a.audience = ?';
        $args[]  = $_GET['audience'];
    }

    // What this key may read: its company scope, the audience ladder, and the
    // access list when it lands — from includes/knowledge/visibility.php, so the
    // API cannot drift from the UI.
    //
    // Lifecycle is deliberately 'any': this endpoint has its own is_published /
    // is_archived filters above, driven by query parameters, and the REST API is
    // an authoring interface as much as a reading one. Lifecycle is not a
    // permission, which is exactly why it is a separate knob.
    //
    // ⚠️ forApiKey(), NOT forAnalyst(). A key carries its own company_scope —
    // possibly several companies — and does not follow its analyst's header
    // switcher. Mirrors apiKeyKnowledgeFilter(), which this replaces.
    [$visSql, $visParams] = knowledgeVisibilitySql($conn, KnowledgeViewer::forApiKey($conn, $apiKey), 'a', ['lifecycle' => 'any']);
    if ($visSql !== '') {
        $where[] = ltrim(substr($visSql, 5));   // strip the leading ' AND '
        $args    = array_merge($args, $visParams);
    }

    $sortable = [
        'modified_at' => 'a.modified_datetime', 'created_at' => 'a.created_datetime',
        'title' => 'a.title', 'view_count' => 'a.view_count', 'id' => 'a.id',
        'next_review_date' => 'a.next_review_date',
    ];
    $sortParam = trim($_GET['sort'] ?? '-modified_at');
    $desc = strncmp($sortParam, '-', 1) === 0;
    $sortKey = ltrim($sortParam, '-');
    if (!isset($sortable[$sortKey])) {
        apiError(400, 'invalid_parameter', "Unknown sort field '{$sortKey}'. Sortable: " . implode(', ', array_keys($sortable)));
    }
    $orderSql = $sortable[$sortKey] . ($desc ? ' DESC' : ' ASC');

    [$page, $perPage, $offset] = apiPagination();
    $whereSql = implode(' AND ', $where);

    $countStmt = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles a WHERE $whereSql");
    $countStmt->execute($args);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $conn->prepare(apiKnowledgeSelect() . " WHERE $whereSql ORDER BY $orderSql LIMIT $perPage OFFSET $offset");
    $stmt->execute($args);
    $articles = array_map(function ($r) use ($conn) {
        return apiSerializeArticle($conn, $r);
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    apiRespond($articles, 200, [
        'page'        => $page,
        'per_page'    => $perPage,
        'total'       => $total,
        'total_pages' => (int)ceil($total / $perPage),
    ]);
}

// ---------------------------------------------------------------------------
// GET /knowledge/articles/{id}
// ---------------------------------------------------------------------------
function apiKnowledgeArticlesGet(PDO $conn, array $apiKey, array $params, array $body): void {
    $row = apiLoadArticle($conn, $params[0], $apiKey);

    // Machine reads don't inflate view stats unless asked to (deliberate
    // divergence from the UI, which counts every open).
    if (($_GET['count_view'] ?? '') === 'true' && !(int)$row['is_archived']) {
        $conn->prepare("UPDATE knowledge_articles SET view_count = view_count + 1 WHERE id = ?")->execute([$params[0]]);
        $row['view_count'] = (int)$row['view_count'] + 1;
    }

    apiRespond(apiSerializeArticle($conn, $row, true));
}

// ---------------------------------------------------------------------------
// POST /knowledge/articles
// ---------------------------------------------------------------------------
function apiKnowledgeArticlesCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        if (array_key_exists('access', $body)) apiRequirePermission($apiKey, 'knowledge_access', 'manage');
        if (array_key_exists('processing', $body)) apiRequirePermission($apiKey, 'knowledge_imports', 'manage');
        $ctx = apiKnowledgeWriteOptions($conn, $apiKey, $body, false);
        $res = KnowledgeTransferService::createOnce($conn, $ctx, 'article', 0, $body,
            static function () use ($conn, $ctx, $body) { return KnowledgeService::saveArticle($conn, $ctx, $body); });
        if (!$res['replayed']) $res = KnowledgeService::finishSave($conn, $res, KnowledgeProcessing::suppresses($body));
        $out = apiSerializeArticle($conn, apiLoadArticle($conn, $res['id'], $apiKey), true);
        $out['replayed'] = $res['replayed'];
        $out['processing'] = $res['processing'] ?? ['search' => 'not_repeated', 'ai' => 'not_repeated', 'workflows' => 'not_repeated'];
        if ($res['replayed']) apiRespond($out, 200);
        apiRespond($out, 201);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// ---------------------------------------------------------------------------
// PATCH /knowledge/articles/{id}
// ---------------------------------------------------------------------------
function apiKnowledgeArticlesUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        if (array_key_exists('access', $body)) apiRequirePermission($apiKey, 'knowledge_access', 'manage');
        if (array_key_exists('processing', $body)) apiRequirePermission($apiKey, 'knowledge_imports', 'manage');
        $ctx = apiKnowledgeWriteOptions($conn, $apiKey, $body, true);
        $res = KnowledgeService::saveArticle($conn, $ctx, array_merge($body, ['id' => (int)$params[0]]));
        apiRespond(apiSerializeArticle($conn, apiLoadArticle($conn, $res['id'], $apiKey), true) + ['processing' => $res['processing']]);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// ---------------------------------------------------------------------------
// DELETE (archive) / restore / permanent purge — the recycle-bin semantics
// ---------------------------------------------------------------------------
function apiKnowledgeArticlesDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        KnowledgeService::archiveArticle($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]);
        apiRespond(['id' => $params[0], 'archived' => true]);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

/**
 * POST /knowledge/articles/{id}/restore - brings an article back from the recycle bin
 * through KnowledgeService and returns it.
 */
function apiKnowledgeArticlesRestore(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        KnowledgeService::restoreArticle($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]);
        apiRespond(apiSerializeArticle($conn, apiLoadArticle($conn, $params[0], $apiKey), true));
    } catch (ServiceError $e) { apiFailFromService($e); }
}

/**
 * DELETE /knowledge/articles/{id}/permanent - permanently deletes an archived article
 * through KnowledgeService.
 */
function apiKnowledgeArticlesPurge(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        KnowledgeService::purgeArticle($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]);
        apiRespond(['id' => $params[0], 'deleted' => true]);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// ---------------------------------------------------------------------------
// Versions
// ---------------------------------------------------------------------------
function apiKnowledgeVersionsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLoadArticle($conn, $params[0], $apiKey);
    $stmt = $conn->prepare(
        "SELECT v.version, v.title, v.saved_datetime, v.saved_by_id, a.full_name AS saved_by_name
         FROM knowledge_article_versions v LEFT JOIN analysts a ON a.id = v.saved_by_id
         WHERE v.article_id = ? ORDER BY v.version DESC"
    );
    $stmt->execute([$params[0]]);
    apiRespond(array_map(function ($v) {
        return [
            'version'  => (int)$v['version'],
            'title'    => $v['title'],
            'saved_by' => $v['saved_by_id'] === null ? null : ['id' => (int)$v['saved_by_id'], 'name' => $v['saved_by_name']],
            'saved_at' => apiIsoDate($v['saved_datetime']),
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
}

/**
 * GET /knowledge/articles/{id}/versions/{version} - one saved version of an article:
 * title, body HTML, who saved it and when.
 */
function apiKnowledgeVersionsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLoadArticle($conn, $params[0], $apiKey);
    $stmt = $conn->prepare(
        "SELECT v.version, v.title, v.body, v.saved_datetime, v.saved_by_id, a.full_name AS saved_by_name
         FROM knowledge_article_versions v LEFT JOIN analysts a ON a.id = v.saved_by_id
         WHERE v.article_id = ? AND v.version = ?"
    );
    $stmt->execute([$params[0], $params[1]]);
    $v = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$v) {
        apiError(404, 'not_found', 'Version not found.');
    }
    apiRespond([
        'version'   => (int)$v['version'],
        'title'     => $v['title'],
        'body_html' => $v['body'],
        'saved_by'  => $v['saved_by_id'] === null ? null : ['id' => (int)$v['saved_by_id'], 'name' => $v['saved_by_name']],
        'saved_at'  => apiIsoDate($v['saved_datetime']),
    ]);
}

// ---------------------------------------------------------------------------
// GET /knowledge/tags — tag list with published article counts
// ---------------------------------------------------------------------------
function apiKnowledgeTagsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $rows = $conn->query(
        "SELECT t.id, t.name,
                COUNT(DISTINCT CASE WHEN a.is_published = 1 AND (a.is_archived = 0 OR a.is_archived IS NULL)
                                    THEN a.id END) AS article_count
         FROM knowledge_tags t
         LEFT JOIN knowledge_article_tags at ON at.tag_id = t.id
         LEFT JOIN knowledge_articles a ON a.id = at.article_id
         GROUP BY t.id, t.name
         ORDER BY t.name"
    )->fetchAll(PDO::FETCH_ASSOC);
    apiRespond(array_map(function ($t) {
        return [
            'id'            => (int)$t['id'],
            'name'          => $t['name'],
            'article_count' => (int)$t['article_count'],
        ];
    }, $rows));
}
