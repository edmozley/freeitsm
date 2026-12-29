<?php
/**
 * Knowledge articles linked to CMDB configuration items (GH #639).
 *
 * "The operational procedures for this server, the troubleshooting steps for this switch" - kept
 * on the CI, so whoever opens the CI finds them. A row in knowledge_cmdb_objects, like the CI's
 * tickets, changes, projects and domains (ticket_cmdb_objects, change_cmdb_objects...).
 *
 * TRAP: every read goes through knowledgeVisibilitySql() - a link never shows an article to
 * someone who could not otherwise read it (its audience, company and access list still decide),
 * and a CI is only touched by an analyst who can reach it (analystCanAccessCmdbObject()).
 * Linking changes neither the article nor the CI, so it needs to be able to READ the article and
 * reach the CI - and not to have read-only access to the CMDB.
 *
 * Before Database Verification there is no table: kbCmdbReady() is false and the CI page shows nothing.
 */
require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/visibility.php';

/** Has Database Verification made the link table? */
function kbCmdbReady(PDO $conn): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try { $conn->query('SELECT article_id FROM knowledge_cmdb_objects LIMIT 0'); return $ok = true; }
    catch (Throwable $e) { return $ok = false; }
}

/**
 * The articles linked to a CI that this analyst may read, newest link first.
 *
 * @return array<int, array{id:int, title:string, audience:string, is_published:bool, linked_by:?string, linked_at:?string}>
 */
function kbCmdbArticlesFor(PDO $conn, int $analystId, int $ciId): array
{
    if (!kbCmdbReady($conn) || !analystCanAccessCmdbObject($conn, $analystId, $ciId)) return [];
    $viewer = KnowledgeViewer::forAnalyst($conn, $analystId);
    [$vis, $params] = knowledgeVisibilitySql($conn, $viewer, 'a', ['lifecycle' => 'unarchived']);
    $s = $conn->prepare("SELECT a.id, a.title, a.audience, a.is_published, an.full_name AS linked_by, l.linked_datetime
                           FROM knowledge_cmdb_objects l
                           JOIN knowledge_articles a ON a.id = l.article_id
                      LEFT JOIN analysts an ON an.id = l.linked_by_analyst_id
                          WHERE l.cmdb_object_id = ? $vis
                       ORDER BY l.linked_datetime DESC, a.title");
    $s->execute(array_merge([$ciId], $params));
    return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'audience' => (string)$r['audience'],
        'is_published' => (bool)$r['is_published'], 'linked_by' => $r['linked_by'], 'linked_at' => $r['linked_datetime']], $s->fetchAll(PDO::FETCH_ASSOC));
}

/** Articles this analyst may read whose title matches, not already linked to the CI - for the picker. */
function kbCmdbSearch(PDO $conn, int $analystId, int $ciId, string $q): array
{
    if (!kbCmdbReady($conn) || !analystCanAccessCmdbObject($conn, $analystId, $ciId)) return [];
    $viewer = KnowledgeViewer::forAnalyst($conn, $analystId);
    [$vis, $params] = knowledgeVisibilitySql($conn, $viewer, 'a', ['lifecycle' => 'unarchived']);
    $q = trim($q);
    $sql = "SELECT a.id, a.title FROM knowledge_articles a
             WHERE NOT EXISTS (SELECT 1 FROM knowledge_cmdb_objects l WHERE l.article_id = a.id AND l.cmdb_object_id = ?) $vis";
    $args = array_merge([$ciId], $params);
    if ($q !== '') { $sql .= ' AND a.title LIKE ?'; $args[] = '%' . $q . '%'; }
    $s = $conn->prepare($sql . ' ORDER BY a.modified_datetime DESC LIMIT 15');
    $s->execute($args);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => (string)$r['title']], $s->fetchAll(PDO::FETCH_ASSOC));
}

/** Link or unlink. Refused unless the analyst can reach the CI, may change the CMDB, and can read the article. */
function kbCmdbSetLink(PDO $conn, ActorContext $ctx, int $articleId, int $ciId, bool $link): void
{
    if (!kbCmdbReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run System -> Database Verification first.');
    $aid = (int)$ctx->actorId;
    if (!analystCanAccessCmdbObject($conn, $aid, $ciId)) throw new ServiceError('not_found', 'not_found', 'Configuration item not found.');
    if (analystModuleLevel($conn, $aid, 'cmdb') === 'read') throw new ServiceError('forbidden', 'read_only', 'You have read-only access to the CMDB.');
    if (!knowledgeCanRead($conn, KnowledgeViewer::forAnalyst($conn, $aid), $articleId, ['lifecycle' => 'unarchived'])) {
        throw new ServiceError('not_found', 'not_found', 'Article not found.');
    }
    if ($link) {
        $conn->prepare('INSERT IGNORE INTO knowledge_cmdb_objects (article_id, cmdb_object_id, linked_by_analyst_id, linked_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())')
             ->execute([$articleId, $ciId, $aid ?: null]);
    } else {
        $conn->prepare('DELETE FROM knowledge_cmdb_objects WHERE article_id = ? AND cmdb_object_id = ?')->execute([$articleId, $ciId]);
    }
}
