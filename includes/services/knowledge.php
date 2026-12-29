<?php
/**
 * KnowledgeService — the shared write rules for the Knowledge Base:
 * article create/update (tags + save-as-version + best-effort embedding
 * regeneration) and the recycle-bin trio archive / restore / purge.
 *
 * Shared by the UI endpoints (api/knowledge/*.php) and the REST API
 * (api/v1/resources/knowledge.php). Each caller passes an ActorContext +
 * canonical input; this layer validates + writes and returns the affected id(s)
 * or throws ServiceError. It never emits HTTP.
 *
 * Canonical behaviour = the API resource's: title required + ≤255 chars, owner
 * must be a real active analyst, next_review_date validated, updating an
 * archived article is refused (409), and the recycle-bin guards (archive an
 * archived article / restore a live one / purge a live one → 409). Articles are
 * created *published* unless the caller passes is_published => false; the
 * callers that do include migration clients and the Knowledge assistant, whose AI-written drafts must
 * reach a human before a reader. Bodies are TinyMCE HTML stored verbatim (no
 * sanitisation exists anywhere).
 *
 * ⚙️ Side effect: after a save, the OpenAI search embedding is regenerated so
 * AI chat / vector search keep working. It is deliberately BEST-EFFORT — it runs
 * *after* the article is committed, is wrapped in try/catch, and any failure
 * (no key configured, an invalid key, a missing key file, an OpenAI error/
 * timeout) is swallowed. The article is always saved regardless; the embedding
 * just doesn't get updated. This service requires encryption.php so the step
 * works on BOTH the UI and the API (the API path historically lacked
 * decryptValue() and silently skipped embeddings — #727 fixed that so
 * API-written articles are searchable too). No key configured → still a clean
 * no-op.
 *
 * Canonical input keys: title, body_html, tags[], owner_id, next_review_date,
 * save_as_version, tenant_id, audience, folder_id, is_published, access,
 * expected_revision, required_image_ids and processing. The UI adapter maps its
 * `body` to `body_html`. processing=suppress skips AI/workflow calls; search
 * indexing still runs after commit, and callers receive processing outcomes.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/knowledge_transfer.php';
require_once __DIR__ . '/../knowledge/processing.php';
require_once __DIR__ . '/../encryption.php';   // decryptValue() for the embedding step (safe: only reads the key file when actually called)
require_once __DIR__ . '/../ai_embeddings.php';   // aiEmbed(), aiEmbeddingText()
require_once __DIR__ . '/../knowledge/kb_embeddings.php';   // GH #449: the configured embedding model
require_once __DIR__ . '/../knowledge/audience.php';
require_once __DIR__ . '/../knowledge/audit.php';   // every write leaves a history row
require_once __DIR__ . '/../knowledge/classifications.php';   // GH #640
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../knowledge/visibility.php';   // knowledgeCanRead(), knowledgeFolderIsReadable()
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';

class KnowledgeService
{
    /**
     * Validate a submitted company for an article.
     *
     * '' / null => NULL => shared with every company (the default, and what every
     * pre-multi-tenancy article is). Otherwise it must be a real company the actor
     * can actually reach — an analyst restricted to two clients must not be able to
     * file an article against a third, and an API key inherits the same scope.
     *
     * Returns the id to store, or null for shared.
     *
     * @param mixed $raw  the tenant_id from the request; '', null or 0 means shared with every company
     */
    private static function resolveTenantId(PDO $conn, ActorContext $ctx, $raw): ?int
    {
        if ($raw === '' || $raw === null) return null;
        $tenantId = (int)$raw;
        if ($tenantId <= 0) return null;

        if (!getTenantById($conn, $tenantId)) {
            throw new ServiceError('validation', 'invalid_field', "'tenant_id' is not a known company.");
        }
        // companyScope null = every company (single-company install, or an
        // all-access analyst/key). Otherwise it is the explicit allowed list.
        $scope = $ctx->companyScope;
        if (is_array($scope) && !in_array($tenantId, array_map('intval', $scope), true)) {
            throw new ServiceError('forbidden', 'forbidden', 'You do not have access to that company.');
        }
        return $tenantId;
    }

    /**
     * Validate a submitted folder.
     *
     * '' / null => NULL => the root, which is where every article lived before
     * folders existed and where anything unfiled belongs.
     *
     * A folder that does not exist is REJECTED rather than quietly becoming the
     * root: filing a document somewhere and finding it at the top level instead
     * is the kind of silent miss that makes people distrust the whole tree. Same
     * reasoning as resolveAudience() rejecting a bogus value on the write path
     * while the read path normalises.
     *
     * @param mixed $raw  the folder_id from the request; '', null or 0 means the root
     */
    private static function resolveFolderId(PDO $conn, ActorContext $ctx, $raw): ?int
    {
        if ($raw === '' || $raw === null) return null;
        $id = (int)$raw;
        if ($id <= 0) return null;
        $st = $conn->prepare("SELECT 1 FROM knowledge_folders WHERE id = ?" . knowledgeLiveFolderSql($conn) . " FOR UPDATE");
        $st->execute([$id]);
        // A folder you cannot read is, to you, not a folder - the same words
        // as one that does not exist, so an id gives nothing away. Filing an
        // article into it used to be allowed (report item 8, October 2026).
        $viewer = self::viewerFor($conn, $ctx);
        if (!$st->fetchColumn() || ($viewer && !knowledgeFolderIsReadable($conn, $viewer, $id))) {
            throw new ServiceError('validation', 'invalid_field', "'folder_id' is not a known folder.");
        }
        return $id;
    }

    /**
     * Validate a submitted audience. Unlike the read path — which normalises junk
     * down to 'internal' so a bad value can never widen visibility — a WRITE with a
     * bogus audience is a caller bug and is rejected outright, so nobody silently
     * saves an article as internal while believing they published it.
     *
     * @param mixed $raw  the audience from the request, an Audience value; '' or null means internal
     */
    private static function resolveAudience($raw): string
    {
        if ($raw === '' || $raw === null) return Audience::INTERNAL;
        if (!Audience::isValid($raw)) {
            throw new ServiceError('validation', 'invalid_field',
                "'audience' must be one of: " . implode(', ', Audience::all()) . '.');
        }
        return (string)$raw;
    }

    /**
     * Refuse to touch an article belonging to a company this actor cannot reach.
     *
     * These mutations previously took a bare id and checked nothing, which was
     * harmless while Knowledge was install-wide and every analyst could see every
     * article. Now that articles have owners, an id is a guess away.
     *
     * A SHARED article (tenant_id NULL) is everyone's, so anyone may act on it.
     * companyScope null = every company (single-company install, or an all-access
     * analyst/key).
     *
     * @param int $articleId  the knowledge article being changed
     */
    private static function assertCanAccessArticle(PDO $conn, ActorContext $ctx, int $articleId): void
    {
        $stmt = $conn->prepare("SELECT tenant_id FROM knowledge_articles WHERE id = ?");
        $stmt->execute([$articleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;                                  // loadArticleRow raises the 404

        $scope = $ctx->companyScope;
        if (is_array($scope) && $row['tenant_id'] !== null   // null = shared with everyone
            && !in_array((int)$row['tenant_id'], array_map('intval', $scope), true)) {
            throw new ServiceError('forbidden', 'forbidden', 'That article belongs to a company you do not have access to.');
        }

        // 🔴 And the article must be one this actor may READ. The company check
        // alone let an analyst who was denied an article - by its folder or its
        // own access list - edit, move, archive, restore or purge it by id. The
        // folder drag-and-drop already checked both ends; these paths did not.
        // Reported privately, October 2026. Same words as a missing article.
        $viewer = self::viewerFor($conn, $ctx);
        if ($viewer && !knowledgeCanRead($conn, $viewer, $articleId, ['lifecycle' => 'any'])) {
            throw new ServiceError('not_found', 'not_found', 'Article not found.');
        }
    }

    /**
     * Who is acting, as Knowledge's read rules see them: this analyst (for the
     * access lists), across the companies the context already allows - the same
     * scope the company check above uses. Null for the system actor: internal
     * callers are not restricted.
     *
     * TRAP: not KnowledgeViewer::forAnalyst(). That reads the analyst's ACTIVE
     *   company from the header switcher, which is right for a LIST and wrong for
     *   a write by id: an administrator switched to company A could no longer edit
     *   an article in company B they can perfectly well reach.
     */
    private static function viewerFor(PDO $conn, ActorContext $ctx): ?KnowledgeViewer
    {
        if ($ctx->actorId <= 0) return null;
        return KnowledgeViewer::forApiKey($conn, ['analyst_id' => $ctx->actorId, 'company_scope' => $ctx->companyScope]);
    }

    // ======================================================================
    //  Articles
    // ======================================================================

    /**
     * The tags of several articles in one query, keyed by article id, each list in name
     * order: [articleId => [['id' => .., 'name' => ..], ..]]. An article with no tags is
     * absent, so callers default it to []. It reads only the ids it is given - the caller
     * has already applied visibility, so a hidden article's tags never come back.
     * Used by the article list and the recycle bin (PR #517).
     *
     * @param int[] $articleIds  articles the caller may show
     * @return array<int, array<int, array{id:int, name:string}>>
     */
    public static function tagsForArticles(PDO $conn, array $articleIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $articleIds))));
        if (!$ids) return [];
        $st = $conn->prepare("SELECT kat.article_id, t.id, t.name
                                FROM knowledge_article_tags kat
                                JOIN knowledge_tags t ON t.id = kat.tag_id
                               WHERE kat.article_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                               ORDER BY t.name, t.id");
        $st->execute($ids);
        $out = [];
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $out[(int)$r['article_id']][] = ['id' => (int)$r['id'], 'name' => $r['name']];
        }
        return $out;
    }

    // ======================================================================
    //  Versions (GH #465)
    // ======================================================================

    /** GH #465: Knowledge -> Settings -> Versions - keep a version on every save that changes the text. */
    public static function autoVersionOn(PDO $conn): bool
    {
        try {
            $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_auto_version'");
            $st->execute();
            return $st->fetchColumn() === '1';
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * GH #465: an article's versions, newest first - the CURRENT text first (is_current), then
     * each saved one. A saved version holds the text as it was BEFORE the save that kept it,
     * under the number it had then; the article row holds the current one.
     */
    public static function listVersions(PDO $conn, ActorContext $ctx, int $articleId): array
    {
        $cur = self::loadArticleRow($conn, $articleId);
        self::assertCanAccessArticle($conn, $ctx, $articleId);
        $st = $conn->prepare(
            "SELECT v.version, v.title, v.saved_datetime, a.full_name AS saved_by
               FROM knowledge_article_versions v LEFT JOIN analysts a ON a.id = v.saved_by_id
              WHERE v.article_id = ? ORDER BY v.version DESC, v.id DESC"
        );
        $st->execute([$articleId]);
        $who = $conn->prepare("SELECT full_name FROM analysts WHERE id = ?");
        $who->execute([(int)($cur['author_id'] ?? 0)]);
        $out = [[
            'version'    => (int)($cur['version'] ?? 1),
            'title'      => (string)$cur['title'],
            'is_current' => true,
            'saved_at'   => $cur['modified_datetime'] ?? null,
            'saved_by'   => null,   // the article row does not record who saved it last
        ]];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $out[] = ['version' => (int)$v['version'], 'title' => (string)$v['title'], 'is_current' => false,
                      'saved_at' => $v['saved_datetime'], 'saved_by' => $v['saved_by']];
        }
        return $out;
    }

    /** GH #465: one version's title and body - the current one when $version is the article's own. */
    public static function getVersion(PDO $conn, ActorContext $ctx, int $articleId, int $version): array
    {
        $cur = self::loadArticleRow($conn, $articleId);
        self::assertCanAccessArticle($conn, $ctx, $articleId);
        if ($version === (int)($cur['version'] ?? 1)) {
            return ['version' => $version, 'title' => (string)$cur['title'], 'body_html' => (string)$cur['body'], 'is_current' => true];
        }
        $st = $conn->prepare("SELECT version, title, body FROM knowledge_article_versions WHERE article_id = ? AND version = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$articleId, $version]);
        $v = $st->fetch(PDO::FETCH_ASSOC);
        if (!$v) throw new ServiceError('not_found', 'not_found', 'Version not found.');
        return ['version' => (int)$v['version'], 'title' => (string)$v['title'], 'body_html' => (string)$v['body'], 'is_current' => false];
    }

    /**
     * GH #465: put a saved version back. The current text is kept as a version FIRST (the
     * ordinary "Save as new version" path), so a restore never loses anything and can itself
     * be undone. Recorded in the article's audit as version_restore, with the version number.
     *
     * @return array  saveArticle()'s result, plus 'version' - the article's new version number
     */
    public static function restoreVersion(PDO $conn, ActorContext $ctx, int $articleId, int $version): array
    {
        $v = self::getVersion($conn, $ctx, $articleId, $version);
        if ($v['is_current']) throw new ServiceError('validation', 'invalid_field', 'That is already the current version.');
        $res = self::saveArticle($conn, $ctx, ['id' => $articleId, 'title' => $v['title'], 'body_html' => $v['body_html'], 'save_as_version' => true]);
        require_once __DIR__ . '/../knowledge/audit.php';
        knowledgeAuditLog($conn, 'article', $articleId, 'version_restore', $ctx->actorId > 0 ? $ctx->actorId : null, ['version' => $version]);
        $res['version'] = (int)$conn->query('SELECT version FROM knowledge_articles WHERE id = ' . (int)$articleId)->fetchColumn();
        return $res;
    }

    /**
     * Create (no id) or update (id present) an article. Returns ['id','created','embedding_generated'].
     *
     * @param array $in  id (absent = new), title, body_html, owner_id, next_review_date, tenant_id, audience, folder_id,
     *     tags, is_published, save_as_version - on update only keys sent are changed
     */
    public static function saveArticle(PDO $conn, ActorContext $ctx, array $in): array
    {
        $suppress = KnowledgeProcessing::suppresses($in);
        $owns = !$conn->inTransaction();
        $result = KnowledgeTransferService::transaction($conn, static function () use ($conn, $ctx, $in) {
            if (!empty($in['id'])) {
                // Lock before reading: snapshots, revision checks and the edit
                // must all describe the same row, even for concurrent UI saves.
                $conn->prepare('SELECT id FROM knowledge_articles WHERE id = ? FOR UPDATE')->execute([(int)$in['id']]);
                if (array_key_exists('expected_revision', $in)) {
                    self::assertCanAccessArticle($conn, $ctx, (int)$in['id']);
                    KnowledgeTransferService::checkRevision($conn, 'article', (int)$in['id'], $in['expected_revision']);
                }
            }
            // GH #423: a picture embedded in the body meets the same size limit as an uploaded one.
            if (array_key_exists('body_html', $in)) {
                require_once __DIR__ . '/knowledge_images.php';
                $previous = '';
                if (!empty($in['id'])) {
                    $pb = $conn->prepare('SELECT body FROM knowledge_articles WHERE id = ?');
                    $pb->execute([(int)$in['id']]);
                    $previous = (string)$pb->fetchColumn();
                }
                KnowledgeImageService::assertEmbeddedWithinLimit($conn, (string)$in['body_html'], $previous);
            }
            $result = self::saveArticleData($conn, $ctx, $in);
            if (array_key_exists('access', $in)) {
                KnowledgeTransferService::setAccess($conn, $ctx, 'article', $result['id'], $in['access']);
            }
            if (array_key_exists('required_image_ids', $in)) {
                require_once __DIR__ . '/knowledge_images.php';
                if (!is_array($in['required_image_ids']) || !array_is_list($in['required_image_ids'])) {
                    throw new ServiceError('validation', 'invalid_field', 'required_image_ids must be an array of image IDs.');
                }
                foreach ($in['required_image_ids'] as $imageId) {
                    $imageId = KnowledgeTransferService::nullableId($imageId, 'required_image_ids');
                    $st = $conn->prepare('SELECT * FROM knowledge_images WHERE id = ? AND article_id = ?');
                    $st->execute([$imageId, $result['id']]);
                    $image = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$image) throw new ServiceError('validation', 'missing_image', 'A required image is missing or belongs to another article. Upload it before completing the article.');
                    try { $path = KnowledgeImageService::path($image); }
                    catch (ServiceError $e) { throw new ServiceError('validation', 'missing_image', 'A required image file is missing. Restore it before completing the article.'); }
                    if (!hash_equals($image['sha256'], hash_file('sha256', $path))) {
                        throw new ServiceError('validation', 'missing_image', 'A required image is damaged. Restore it before completing the article.');
                    }
                }
            }
            return $result;
        });
        // TRAP: a caller joining a transaction owns the post-commit step too.
        // No AI request or workflow can observe an uncommitted article/ACL.
        return $owns ? self::finishSave($conn, $result, $suppress) : $result;
    }

    /** Apply the save inside the transaction owned by saveArticle or its caller. */
    private static function saveArticleData(PDO $conn, ActorContext $ctx, array $in): array
    {
        if (!empty($in['id'])) {
            $articleId = (int)$in['id'];
            $current   = self::loadArticleRow($conn, $articleId);     // 404 if gone
            self::assertCanAccessArticle($conn, $ctx, $articleId);    // not another company's
            if ((int)$current['is_archived']) {
                throw new ServiceError('conflict', 'conflict', 'Article is in the recycle bin. Restore it before updating.');
            }
            if (!array_diff_key($in, ['id' => true])) {
                throw new ServiceError('validation', 'missing_field', 'No fields to update.');
            }

            $newTitle = $current['title'];
            if (array_key_exists('title', $in)) {
                $newTitle = trim((string)$in['title']);
                if ($newTitle === '') {
                    throw new ServiceError('validation', 'invalid_field', "'title' cannot be empty.");
                }
                if (mb_strlen($newTitle) > 255) {
                    throw new ServiceError('validation', 'invalid_field', "'title' must be at most 255 characters.");
                }
            }
            $newBody = array_key_exists('body_html', $in) ? (string)$in['body_html'] : (string)$current['body'];

            $updates = ['title = ?', 'body = ?', 'modified_datetime = UTC_TIMESTAMP()'];
            $args    = [$newTitle, $newBody];

            if (array_key_exists('owner_id', $in)) {
                $ownerId = ($in['owner_id'] === '' || $in['owner_id'] === null) ? null : (int)$in['owner_id'];
                if ($ownerId !== null) {
                    self::resolveAnalyst($conn, $ownerId);
                }
                $updates[] = 'owner_id = ?';
                $args[]    = $ownerId;
            }
            if (array_key_exists('next_review_date', $in)) {
                $updates[] = 'next_review_date = ?';
                $args[]    = self::parseDateOnly($in['next_review_date'], 'next_review_date');
            }
            // Company + audience are only touched when the caller sends them, so an
            // adapter that knows nothing about either (or a partial PATCH) can never
            // silently reset an article to shared+internal.
            if (array_key_exists('tenant_id', $in)) {
                $updates[] = 'tenant_id = ?';
                $args[]    = self::resolveTenantId($conn, $ctx, $in['tenant_id']);
            }
            if (array_key_exists('audience', $in)) {
                $updates[] = 'audience = ?';
                $args[]    = self::resolveAudience($in['audience']);
            }
            // GH #640: its classification - only when sent, and only once the column exists.
            if (array_key_exists('classification_id', $in) && kbClassReady($conn)) {
                $updates[] = 'classification_id = ?';
                $args[]    = kbClassResolve($conn, $in['classification_id'], isset($current['classification_id']) ? (int)$current['classification_id'] : null);
            }
            // Which folder it is filed in. Same "only when sent" rule as the two
            // above, for the same reason: an adapter that knows nothing about
            // folders (an older API client or importer) must not silently move
            // an article to the root every time it saves a title.
            if (array_key_exists('folder_id', $in)) {
                $updates[] = 'folder_id = ?';
                $args[]    = self::resolveFolderId($conn, $ctx, $in['folder_id']);
            }

            if (array_key_exists('is_published', $in)) {
                $updates[] = 'is_published = ?';
                $args[] = (int)(bool)$in['is_published'];
            }

            $saveAsVersion = !empty($in['save_as_version']);
            // GH #465: Knowledge -> Settings -> Versions can keep a version on EVERY save that
            // changes the title or the text. Off by default - only "Save as new version" keeps
            // one, as before. Needs a person to file it under (saved_by_id is an analyst).
            if (!$saveAsVersion && $ctx->actorId > 0 && self::autoVersionOn($conn)
                && ($newTitle !== (string)$current['title'] || $newBody !== (string)$current['body'])) {
                $saveAsVersion = true;
            }

            if ($saveAsVersion) {
                $conn->prepare(
                    "INSERT INTO knowledge_article_versions (article_id, version, title, body, saved_by_id, saved_datetime)
                     SELECT id, version, title, body, ?, UTC_TIMESTAMP() FROM knowledge_articles WHERE id = ?"
                )->execute([$ctx->actorId, $articleId]);
                $updates[] = 'version = version + 1';
            }
            $args[] = $articleId;
            $conn->prepare('UPDATE knowledge_articles SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($args);

            if (isset($in['tags']) && is_array($in['tags'])) {
                self::setTags($conn, $articleId, $in['tags']);
            }
            // Every write leaves a history row. Which FIELDS changed, not their
            // values: an audit trail holding old article bodies is a second
            // uncontrolled copy of the content, and knowledge_article_versions
            // already keeps the versions people actually want to restore.
            knowledgeAuditLog($conn, 'article', $articleId, 'edit', $ctx->actorId, [
                'fields' => array_values(array_intersect(array_keys($in),
                    ['title','body_html','tags','owner_id','next_review_date','tenant_id','audience','folder_id','is_published','access'])),
                'save_as_version' => $saveAsVersion,
            ]);
            $published = array_key_exists('is_published', $in) ? (bool)$in['is_published'] : (bool)$current['is_published'];
            return ['id' => $articleId, 'created' => false, 'title' => $newTitle, 'body_html' => $newBody,
                'event' => (!$current['is_published'] && $published) ? 'knowledge.published' : 'knowledge.updated'];
        }

        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') {
            throw new ServiceError('validation', 'missing_field', "'title' is required.");
        }
        if (mb_strlen($title) > 255) {
            throw new ServiceError('validation', 'invalid_field', "'title' must be at most 255 characters.");
        }
        $bodyHtml = (string)($in['body_html'] ?? '');

        $ownerId = null;
        if (isset($in['owner_id']) && $in['owner_id'] !== '' && $in['owner_id'] !== null) {
            $ownerId = (int)$in['owner_id'];
            self::resolveAnalyst($conn, $ownerId);
        }
        $nextReview = self::parseDateOnly($in['next_review_date'] ?? null, 'next_review_date');
        // Omitted => shared with every company, and internal. Both are the safe end:
        // a new article is never narrower than the author expects, and never visible
        // to the public until they say so.
        $tenantId = self::resolveTenantId($conn, $ctx, $in['tenant_id'] ?? null);
        $audience = self::resolveAudience($in['audience'] ?? null);

        // Published unless the caller explicitly asks for a draft. Defaulting to
        // 1 keeps every existing caller (the editor, the REST API, the importer)
        // behaving exactly as before; the Knowledge assistant is the first caller
        // that needs the other answer, because an AI-written article must always
        // land in front of a human before anyone can read it.
        $isPublished = array_key_exists('is_published', $in) ? (int)(bool)$in['is_published'] : 1;

        $conn->prepare(
            "INSERT INTO knowledge_articles
                (title, body, author_id, owner_id, next_review_date,
                 created_datetime, modified_datetime, is_published, view_count,
                 tenant_id, audience, folder_id)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, 0, ?, ?, ?)"
        )->execute([$title, $bodyHtml, $ctx->actorId, $ownerId, $nextReview, $isPublished, $tenantId, $audience,
                    self::resolveFolderId($conn, $ctx, $in['folder_id'] ?? null)]);
        $articleId = (int)$conn->lastInsertId();
        // GH #640: a new article's classification, when sent (the INSERT above stays as it was).
        if (array_key_exists('classification_id', $in) && kbClassReady($conn)) {
            $conn->prepare('UPDATE knowledge_articles SET classification_id = ? WHERE id = ?')
                 ->execute([kbClassResolve($conn, $in['classification_id'], null), $articleId]);
        }

        if (isset($in['tags']) && is_array($in['tags'])) {
            self::setTags($conn, $articleId, $in['tags']);
        }
        knowledgeAuditLog($conn, 'article', $articleId, 'create', $ctx->actorId, ['title' => $title]);

        return ['id' => $articleId, 'created' => true, 'title' => $title, 'body_html' => $bodyHtml,
            'event' => $isPublished ? 'knowledge.published' : null];
    }

    /** Post-commit effects are explicit, independently reported and never replayed. */
    public static function finishSave(PDO $conn, array $result, bool $suppress = false): array
    {
        if ($conn->inTransaction()) throw new LogicException('Knowledge effects require a committed transaction.');
        $processing = ['search' => self::reindexForSearch($conn, $result['id']),
            'ai' => 'suppressed', 'workflows' => 'suppressed'];
        $result['embedding_generated'] = false;
        if (!$suppress) {
            $processing['ai'] = self::updateEmbedding($conn, $result['id'], $result['title'], $result['body_html']);
            $result['embedding_generated'] = $processing['ai'] === 'generated';
            $processing['workflows'] = 'not_applicable';
            if ($result['event'] !== null) {
                try {
                    WorkflowEngine::dispatch($result['event'], ['article' => ['id' => $result['id'], 'title' => $result['title']]]);
                    $processing['workflows'] = 'dispatched';
                } catch (Throwable $e) {
                    error_log('[KnowledgeService workflow] ' . $e->getMessage());
                    $processing['workflows'] = 'failed';
                }
            }
        }
        unset($result['title'], $result['body_html'], $result['event']);
        $result['processing'] = $processing;
        return $result;
    }

    /**
     * Keep the search corpus in step with an article (discussion #53).
     *
     * Called from every path that writes `knowledge_articles`, which is only
     * this service — see the note on searchIndexArticle() for why articles are
     * indexed by direct call while tickets go through the dispatch seam.
     *
     * Never throws. An index that cannot be written must not cost somebody the
     * article they just saved, and an install that has not run Database
     * Verification has no corpus at all, which is a normal state rather than a
     * fault.
     *
     * @param int $articleId  the knowledge article to reindex (or remove from the index)
     */
    private static function reindexForSearch(PDO $conn, int $articleId): string
    {
        try {
            require_once __DIR__ . '/../search/indexer.php';
            if (!searchCorpusReady($conn)) return 'unavailable';
            return searchIndexArticle($conn, $articleId) ? 'indexed' : 'unavailable';
        } catch (Throwable $e) {
            error_log('[KnowledgeService::reindexForSearch] ' . $e->getMessage());
            return 'failed';
        }
    }

    /**
     * Soft-archive an article (move to recycle bin). 404 if gone, 409 if already archived.
     *
     * @param int $id  the knowledge article to move to the recycle bin
     */
    public static function archiveArticle(PDO $conn, ActorContext $ctx, int $id): int
    {
        $row = self::loadArticleRow($conn, $id);
        self::assertCanAccessArticle($conn, $ctx, $id);
        $stmt = $conn->prepare(
            "UPDATE knowledge_articles
             SET is_archived = 1, archived_datetime = UTC_TIMESTAMP(), archived_by_id = ?
             WHERE id = ? AND (is_archived = 0 OR is_archived IS NULL)"
        );
        $stmt->execute([$ctx->actorId, $id]);
        if ($stmt->rowCount() === 0) {
            throw new ServiceError('conflict', 'conflict', 'Article is already in the recycle bin.');
        }
        // Out of the recycle bin's way: an archived article drops out of search,
        // matching the command palette, which has always excluded them.
        self::reindexForSearch($conn, $id);
        WorkflowEngine::dispatch('knowledge.archived', ['article' => ['id' => $id, 'title' => $row['title'] ?? null]]);
        knowledgeAuditLog($conn, 'article', $id, 'delete', $ctx->actorId, ['title' => $row['title'] ?? null]);
        return $id;
    }

    /**
     * Restore an archived article. 404 if gone, 409 if not archived.
     *
     * @param int $id  the archived knowledge article to restore
     */
    public static function restoreArticle(PDO $conn, ActorContext $ctx, int $id): int
    {
        KnowledgeTransferService::transaction($conn, static function () use ($conn, $ctx, $id) {
            $conn->prepare('SELECT id FROM knowledge_articles WHERE id = ? FOR UPDATE')->execute([$id]);
            $row = self::loadArticleRow($conn, $id);
            self::assertCanAccessArticle($conn, $ctx, $id);
            if (!(int)$row['is_archived']) {
                throw new ServiceError('conflict', 'conflict', 'Article is not in the recycle bin.');
            }
            KnowledgeTransferService::restoreFolderPath($conn, $ctx, $row['folder_id'] === null ? null : (int)$row['folder_id']);
            $conn->prepare('UPDATE knowledge_articles SET is_archived = 0, archived_datetime = NULL, archived_by_id = NULL WHERE id = ?')->execute([$id]);
        });
        self::reindexForSearch($conn, $id);   // back out of the bin, back into search
        knowledgeAuditLog($conn, 'article', $id, 'restore', $ctx->actorId, null);
        return $id;
    }

    /**
     * Permanently delete an archived article (+ versions/tags, orphan-tag cleanup). 404/409 guards.
     *
     * @param int $id  the archived knowledge article to delete for good
     */
    public static function purgeArticle(PDO $conn, ActorContext $ctx, int $id): int
    {
        $row = self::loadArticleRow($conn, $id);
        self::assertCanAccessArticle($conn, $ctx, $id);
        if (!(int)$row['is_archived']) {
            throw new ServiceError('conflict', 'conflict', 'Only archived articles can be permanently deleted. DELETE (archive) it first.');
        }
        require_once __DIR__ . '/knowledge_images.php';
        KnowledgeImageService::purgeArticles($conn, [$id]);
        // Children explicitly, not via cascade (versions FK has no cascade; grown installs may lack FKs).
        $conn->prepare("DELETE FROM knowledge_article_versions WHERE article_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM knowledge_article_tags WHERE article_id = ?")->execute([$id]);
        // GH #467: the tickets' record of it (the table may not exist before Database Verification).
        try { $conn->prepare("DELETE FROM ticket_knowledge_articles WHERE article_id = ?")->execute([$id]); } catch (PDOException $e) { if ((string)$e->getCode() !== '42S02') throw $e; }
        $conn->prepare("DELETE FROM knowledge_articles WHERE id = ? AND is_archived = 1")->execute([$id]);
        $conn->exec("DELETE FROM knowledge_tags WHERE id NOT IN (SELECT DISTINCT tag_id FROM knowledge_article_tags)");
        // The article row has gone, so this removes the corpus row rather than
        // rewriting it. There is no foreign key from search_documents to
        // knowledge_articles to do it for us — the FK is on ticket_id only.
        self::reindexForSearch($conn, $id);
        // Written AFTER the row is gone, deliberately: the history outlives the
        // article, and "who permanently deleted this" is the single most likely
        // question anybody will ever ask of this table.
        knowledgeAuditLog($conn, 'article', $id, 'purge', $ctx->actorId, ['title' => $row['title'] ?? null]);
        return $id;
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /**
     * Loads one Knowledge article; throws not found when it does not exist.
     *
     * @param int $id  the knowledge article to load
     */
    private static function loadArticleRow(PDO $conn, int $id): array
    {
        $stmt = $conn->prepare("SELECT * FROM knowledge_articles WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('not_found', 'not_found', 'Article not found.');
        }
        return $row;
    }

    /**
     * Replace the article's tag set: get-or-create each name, relink (mirrors knowledge_save.php).
     *
     * @param int $articleId  the knowledge article whose tags are replaced
     * @param array $tags  tag names; blanks and names over 50 characters are skipped, new names are created
     */
    private static function setTags(PDO $conn, int $articleId, array $tags): void
    {
        $conn->prepare("DELETE FROM knowledge_article_tags WHERE article_id = ?")->execute([$articleId]);
        foreach ($tags as $raw) {
            $name = trim((string)$raw);
            if ($name === '' || mb_strlen($name) > 50) {
                continue;
            }
            $find = $conn->prepare("SELECT id FROM knowledge_tags WHERE name = ?");
            $find->execute([$name]);
            $tagId = $find->fetchColumn();
            if ($tagId === false) {
                $conn->prepare("INSERT INTO knowledge_tags (name, created_datetime) VALUES (?, UTC_TIMESTAMP())")->execute([$name]);
                $tagId = $conn->lastInsertId();
            }
            $conn->prepare("INSERT IGNORE INTO knowledge_article_tags (article_id, tag_id) VALUES (?, ?)")
                 ->execute([$articleId, (int)$tagId]);
        }
    }

    /**
     * Regenerate the article's embedding with the model set on Knowledge -> Settings
     * -> Embeddings (GH #449) — best-effort, after commit, reported in the save result
     * as generated, not_configured or failed.
     *
     * @param int $articleId  the knowledge article
     * @param string $title  the article's title
     * @param string $body  the article's body as HTML; tags are stripped before it is sent
     */
    private static function updateEmbedding(PDO $conn, int $articleId, string $title, string $body): string
    {
        try {
            $cfg = kbEmbedConfig($conn);
            if (!aiEmbeddingUsable($cfg)) {
                return 'not_configured';
            }
            return kbEmbedArticle($conn, $cfg, $articleId, $title, $body)['ok'] ? 'generated' : 'failed';
        } catch (Exception) {
            // Embedding is a bonus, never a blocker — same as the UI.
        }
        return 'failed';
    }

    /**
     * Validate an analyst id exists + is active (throwing twin of apiResolveAnalyst).
     *
     * @param int $analystId  the analyst named as the article's owner - not the actor
     */
    private static function resolveAnalyst(PDO $conn, int $analystId): void
    {
        $stmt = $conn->prepare("SELECT full_name FROM analysts WHERE id = ? AND is_active = 1");
        $stmt->execute([$analystId]);
        if ($stmt->fetchColumn() === false) {
            throw new ServiceError('validation', 'invalid_field', "Unknown or inactive analyst id: {$analystId}");
        }
    }

    /**
     * Validate an optional YYYY-MM-DD date (throwing twin of apiParseDateOnly).
     *
     * @param mixed $value  the date from the request, Y-m-d; null or '' gives null
     * @param string $field  the request field name, used in the error message
     */
    private static function parseDateOnly($value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('Y-m-d', (string)$value);
        if (!$d || $d->format('Y-m-d') !== (string)$value) {
            throw new ServiceError('validation', 'invalid_field', "'{$field}' must be a date in YYYY-MM-DD format.");
        }
        return (string)$value;
    }

    // ------------------------------------------------------------------
    //  Reads for the AI tools (MCP expansion Wave 2 - reviews_due).
    // ------------------------------------------------------------------

    /**
     * Live articles whose review date has passed or falls in the next $days days, soonest first -
     * the Review tab's Overdue + Upcoming, through the same visibility rule. A reader
     * ['analyst_id' => int, 'company_scope' => ?int[]]: its companies narrowed, never widened
     * (readerCompanyScope()), then KnowledgeViewer::forApiKey() - so access lists apply too.
     *
     * @param bool $mineOnly  only articles the reader owns
     * @param int  $days      1-365
     * @return array{rows: array, no_date: int} rows: id, title, next_review_date, owner, overdue (bool);
     *               no_date = live articles (in the same scope and owner filter) with no review date
     */
    public static function reviewsDueFor(PDO $conn, array $reader, bool $mineOnly, int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $analystId = (int)$reader['analyst_id'];
        $viewer = KnowledgeViewer::forApiKey($conn, ['analyst_id' => $analystId,
            'company_scope' => readerCompanyScope($conn, $analystId, $reader['company_scope'] ?? null)]);
        [$vSql, $vArgs] = knowledgeVisibilitySql($conn, $viewer, 'ka', ['lifecycle' => 'live']);
        $mine = $mineOnly ? ' AND ka.owner_id = ?' : '';
        $mineArgs = $mineOnly ? [$analystId] : [];
        $st = $conn->prepare("SELECT ka.id, ka.title, ka.next_review_date, o.full_name AS owner,
                                     (ka.next_review_date < DATE(UTC_TIMESTAMP())) AS overdue
                                FROM knowledge_articles ka LEFT JOIN analysts o ON o.id = ka.owner_id
                               WHERE ka.next_review_date IS NOT NULL
                                 AND ka.next_review_date <= DATE(UTC_TIMESTAMP()) + INTERVAL ? DAY$mine$vSql
                            ORDER BY ka.next_review_date, ka.title LIMIT 50");
        $st->execute(array_merge([$days], $mineArgs, $vArgs));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['overdue'] = (bool)$r['overdue'];
        unset($r);
        $n = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles ka WHERE ka.next_review_date IS NULL$mine$vSql");
        $n->execute(array_merge($mineArgs, $vArgs));
        return ['rows' => $rows, 'no_date' => (int)$n->fetchColumn()];
    }
}
