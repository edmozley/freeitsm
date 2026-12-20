<?php
/**
 * Records that are not tickets, in the search corpus (Global Search).
 *
 * Tasks, changes, problems, contracts and projects each get ONE corpus row:
 * the record's title, and its text fields joined into a plain-text body. The
 * registry below is the only place that says which table, which columns and
 * which module a type belongs to, so the indexer, the backfill, the permission
 * clause and the results page cannot drift apart.
 *
 * WHEN IT RUNS
 * ------------
 * Each module's service calls searchIndexRecordSafe() after its own commit, and
 * so do the few writes that bypass the services. A missed call leaves a row
 * STALE, never LEAKY: who may see a record is judged on the live table at query
 * time (searchRecordVisibilityClause()), not on the copy taken here. The
 * System -> Search rebuild repairs anything stale.
 *
 * ⚠️ DELIBERATELY UNFILTERED, like searchIndexArticle(): rows are filtered when
 * someone searches, never when they are written.
 */

require_once __DIR__ . '/corpus.php';
require_once __DIR__ . '/indexer.php';   // SEARCH_INDEX_MAX_BODY

/**
 * The record types Global Search indexes besides tickets.
 *
 * type => table, title column, body columns (in order), the module that grants
 * access, the results-page group, and the entityLink() type.
 *
 * All five tables read a NULL tenant_id as the Default company (the same as
 * tickets), so every row is scoped with searchCorpusTicketScope().
 */
function searchRecordTypes(): array
{
    return [
        SEARCH_SOURCE_TASK => [
            'table' => 'tasks', 'title' => 'title', 'body' => ['description'],
            'module' => 'tasks', 'group' => 'tasks', 'link' => 'task',
        ],
        SEARCH_SOURCE_CHANGE => [
            'table' => 'changes', 'title' => 'title',
            'body' => ['description', 'reason_for_change', 'risk_evaluation', 'test_plan', 'rollback_plan',
                       'post_implementation_review', 'pir_lessons_learned', 'pir_follow_up'],
            'module' => 'changes', 'group' => 'changes', 'link' => 'change',
        ],
        SEARCH_SOURCE_PROBLEM => [
            'table' => 'problems', 'title' => 'title', 'body' => ['description', 'root_cause', 'workaround'],
            'module' => 'problems', 'group' => 'problems', 'link' => 'problem',
        ],
        SEARCH_SOURCE_CONTRACT => [
            'table' => 'contracts', 'title' => 'title', 'body' => ['description'],
            'module' => 'contracts', 'group' => 'contracts', 'link' => 'contract',
        ],
        SEARCH_SOURCE_PROJECT => [
            'table' => 'projects', 'title' => 'name',
            // number (6.4.0): its issued number, so Global Search finds ORG-AP-IT-2027-0001.
            'body' => ['number', 'summary', 'goal', 'business_case', 'estimated_benefit', 'approval_notes', 'health_note'],
            'module' => 'projects', 'group' => 'projects', 'link' => 'project',
        ],
    ];
}

/**
 * The SQL that judges record rows (and knowledge articles) on their own table,
 * at query time. ANDed onto the search WHERE by searchScopeToSql().
 *
 * One part per type: "not this type, OR this type and still visible":
 *   - the record's company NOW (searchScopeCompanySql() on its tenant_id), so a
 *     record moved to another company stops being found at once, whether or not
 *     anything re-indexed it;
 *   - projects: projectVisibleSql() - members-only projects stay hidden;
 *   - knowledge articles: knowledgeVisibilitySql() with lifecycle 'unarchived',
 *     the analyst list's rule (drafts in, archived out).
 * A part that cannot be built becomes "not this type at all". Fail closed.
 *
 * @param int $analystId  who is searching
 * @param array $scope  the scope so far: tenant_id / tenant_ids / include_default, optional knowledge_viewer
 * @param string $alias  the alias the calling query gives search_documents
 * @return array{0:string,1:array}
 */
function searchRecordVisibilityClause(PDO $conn, int $analystId, array $scope, string $alias = 'sd'): array
{
    $sql = '';
    $params = [];
    $exclude = function (string $type) use (&$sql, &$params, $alias): void {
        $sql .= " AND $alias.source_type <> ?";
        $params[] = $type;
    };

    foreach (searchRecordTypes() as $type => $def) {
        try {
            $have = searchRecordColumns($conn, $def['table']);
            // A table without tenant_id (contracts before Verification) is all
            // the Default company's: 'NULL' as the column reads exactly that way.
            [$cSql, $cParams] = searchScopeCompanySql($scope, isset($have['tenant_id']) ? 'x.tenant_id' : 'NULL');
            $extra = ''; $extraParams = [];
            if ($type === SEARCH_SOURCE_PROJECT) {
                require_once __DIR__ . '/../projects/visibility.php';
                [$extra, $extraParams] = projectVisibleSql($conn, $analystId, 'x', false);   // no analyst: members-only hidden (fail closed)
            } elseif ($type === SEARCH_SOURCE_TASK) {
                // GH #585: a members-only project's tasks, when Projects -> Settings limits them to its team.
                require_once __DIR__ . '/../projects/task_visibility.php';
                [$extra, $extraParams] = taskVisibleSql($conn, $analystId, 'x', false);
            }
            [$dSql, $dParams] = searchScopeDateSql($scope, 'x.created_datetime');
            $sql .= " AND ($alias.source_type <> ? OR EXISTS (SELECT 1 FROM `{$def['table']}` x"
                  . " WHERE x.id = $alias.source_id" . $cSql . $extra . $dSql . "))";
            $params = array_merge($params, [$type], $cParams, $extraParams, $dParams);
        } catch (Throwable $e) {
            error_log('[searchRecordVisibilityClause] ' . $type . ': ' . $e->getMessage());
            $exclude($type);
        }
    }

    try {
        require_once __DIR__ . '/../knowledge/visibility.php';
        $viewer = $scope['knowledge_viewer'] ?? null;
        if (!$viewer instanceof KnowledgeViewer) {
            // Every-company scope: the same explicit company list the corpus
            // filter uses (forApiKey is the explicit-scope constructor). One
            // company: the analyst's own rule, as every other reader uses.
            $viewer = (isset($scope['tenant_ids']) && is_array($scope['tenant_ids']))
                ? KnowledgeViewer::forApiKey($conn, ['analyst_id' => $analystId, 'company_scope' => $scope['tenant_ids']])
                : KnowledgeViewer::forAnalyst($conn, $analystId);
        }
        [$kSql, $kParams] = knowledgeVisibilitySql($conn, $viewer, 'x', ['lifecycle' => 'unarchived']);
        [$dSql, $dParams] = searchScopeDateSql($scope, 'x.created_datetime');
        $sql .= " AND ($alias.source_type <> ? OR EXISTS (SELECT 1 FROM knowledge_articles x"
              . " WHERE x.id = $alias.source_id" . $kSql . $dSql . "))";
        $params = array_merge($params, [SEARCH_SOURCE_KB_ARTICLE], $kParams, $dParams);
    } catch (Throwable $e) {
        error_log('[searchRecordVisibilityClause] kb_article: ' . $e->getMessage());
        $exclude(SEARCH_SOURCE_KB_ARTICLE);
    }

    // Documents: who may see them is documentSearchVisibilityClause()'s job; only
    // the created date is added here, and only when one was asked for.
    [$dSql, $dParams] = searchScopeDateSql($scope, 'x.created_datetime');
    if ($dSql !== '') {
        $sql .= " AND ($alias.source_type <> 'document' OR EXISTS (SELECT 1 FROM documents x"
              . " WHERE x.id = $alias.source_id" . $dSql . "))";
        $params = array_merge($params, $dParams);
    }

    return [$sql, $params];
}

/**
 * The columns a table really has, so an install that has not run Database
 * Verification indexes what it can instead of failing. Cached per request.
 *
 * @param string $table  a table named in searchRecordTypes() - never user input
 * @return array<string,true>
 */
function searchRecordColumns(PDO $conn, string $table): array
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $cols = [];
        foreach ($conn->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string)$c['Field']] = true;
        }
        $cache[$table] = $cols;
    }
    return $cache[$table];
}

/**
 * Index (or reindex) one record. A record that no longer exists has its row
 * removed instead.
 *
 * @param string $type  a key of searchRecordTypes(), e.g. 'change'
 * @param int $id  the record's id in its own table
 * @param int $maxBody  the most characters of each text field to index
 * @return bool  true when a row was written, false when the record is gone
 * @throws InvalidArgumentException for an unknown type
 */
function searchIndexRecord(PDO $conn, string $type, int $id, int $maxBody = SEARCH_INDEX_MAX_BODY): bool
{
    $def = searchRecordTypes()[$type] ?? null;
    if ($def === null) throw new InvalidArgumentException("Unknown search record type '$type'");
    if ($id <= 0) return false;

    $have = searchRecordColumns($conn, $def['table']);
    $cols = ['id', $def['title'], 'created_datetime'];
    foreach ($def['body'] as $c) if (isset($have[$c])) $cols[] = $c;
    // contracts.tenant_id arrives with Database Verification (3.5.0); before
    // that every contract is the Default company's.
    if (isset($have['tenant_id'])) $cols[] = 'tenant_id';

    $st = $conn->prepare("SELECT `" . implode('`,`', $cols) . "` FROM `{$def['table']}` WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        searchCorpusDelete($conn, $type, $id);
        return false;
    }

    $parts = [];
    foreach ($def['body'] as $c) {
        $t = searchCorpusPlainText(isset($r[$c]) ? (string)$r[$c] : '', $maxBody);
        if ($t !== '') $parts[] = $t;
    }

    $tenant = isset($r['tenant_id']) && $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null;
    [$tenantId, $scope] = searchCorpusTicketScope($tenant);

    searchCorpusUpsert($conn, [
        'source_type'     => $type,
        'source_id'       => $id,
        'ticket_id'       => null,
        'tenant_id'       => $tenantId,
        'tenant_scope'    => $scope,
        'is_internal'     => 0,
        'title'           => (string)$r[$def['title']],
        'body'            => implode("\n\n", $parts),
        'source_datetime' => $r['created_datetime'] ?? null,
    ]);
    return true;
}

/**
 * searchIndexRecord() for write paths: never throws, does nothing on an install
 * without the corpus. A search index that cannot be updated must never cost
 * anybody their save.
 *
 * @param string $type  a key of searchRecordTypes()
 * @param int $id  the record's id in its own table
 */
function searchIndexRecordSafe(PDO $conn, string $type, int $id): void
{
    try {
        if (defined('SEARCH_INDEX_FORCE_FAIL') && SEARCH_INDEX_FORCE_FAIL) {
            throw new RuntimeException('forced failure (test)');
        }
        if (!searchCorpusReady($conn)) return;
        searchIndexRecord($conn, $type, $id);
    } catch (Throwable $e) {
        error_log('[searchIndex] ' . $type . ' ' . $id . ': ' . $e->getMessage());
    }
}

/**
 * Remove one record's row, for delete paths. Never throws.
 *
 * @param string $type  a key of searchRecordTypes()
 * @param int $id  the record's id in its own table
 */
function searchUnindexRecordSafe(PDO $conn, string $type, int $id): void
{
    try {
        if (!searchCorpusReady($conn)) return;
        searchCorpusDelete($conn, $type, $id);
    } catch (Throwable $e) {
        error_log('[searchIndex] unindex ' . $type . ' ' . $id . ': ' . $e->getMessage());
    }
}
