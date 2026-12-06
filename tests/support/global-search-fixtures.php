<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Shared fixtures for the Global Search tests (tests/global-search-*.php).
 *
 * Two ZZgs companies (A, B), analysts with different reach, and one record of
 * every searchable type per company, all containing the same word. Every row
 * is ZZgs-named and removed by id in gsFixturesDrop(), which callers run in
 * finally.
 *
 * ⚠️ Rows are committed, never wrapped in a rolled-back transaction: InnoDB does
 * not show uncommitted rows to MATCH ... AGAINST.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/tenancy.php';
require_once __DIR__ . '/../../includes/search/search.php';
require_once __DIR__ . '/../../includes/search/records.php';
require_once __DIR__ . '/../../includes/search/indexer.php';
require_once __DIR__ . '/../../includes/search/documents_index.php';

/**
 * Create the fixtures. Every record's text contains $word.
 *
 * @return array  ids: tenants A/B, analysts full/onlyA/member, records by key
 */
function gsFixtures(PDO $conn, string $word): array
{
    $tag = 'zzgs' . bin2hex(random_bytes(3));
    $f = ['tag' => $tag, 'word' => $word, 'made' => []];
    $track = function (string $table, int $id) use (&$f): int { $f['made'][] = [$table, $id]; return $id; };

    foreach (['A', 'B'] as $k) {
        $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["ZZgs $tag $k"]);
        $f['tenant'][$k] = $track('tenants', (int)$conn->lastInsertId());
        $f['tenant_name'][$k] = "ZZgs $tag $k";
    }

    $mk = function (string $who, int $allTenants) use ($conn, $tag, $track): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?)")
             ->execute(["$tag$who", "ZZgs $who", "$tag$who@example.invalid", $allTenants]);
        return $track('analysts', (int)$conn->lastInsertId());
    };
    $f['analyst']['full']   = $mk('full', 1);
    $f['analyst']['onlyA']  = $mk('onlya', 0);
    $f['analyst']['member'] = $mk('member', 0);
    foreach (['onlyA', 'member'] as $who) {
        $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")
             ->execute([$f['analyst'][$who], $f['tenant']['A']]);
    }

    $creator = $f['analyst']['full'];
    $ins = function (string $sql, array $args, string $table) use ($conn, $track): int {
        $conn->prepare($sql)->execute($args);
        return $track($table, (int)$conn->lastInsertId());
    };
    foreach (['A', 'B'] as $k) {
        $t = $f['tenant'][$k];
        $f['task'][$k]     = $ins("INSERT INTO tasks (title, description, created_by_id, tenant_id) VALUES (?,?,?,?)",
                                  ["ZZgs task $k", "$word task body", $creator, $t], 'tasks');
        $f['change'][$k]   = $ins("INSERT INTO changes (title, description, tenant_id) VALUES (?,?,?)",
                                  ["ZZgs change $k", "$word change body", $t], 'changes');
        $f['problem'][$k]  = $ins("INSERT INTO problems (title, description, tenant_id) VALUES (?,?,?)",
                                  ["ZZgs problem $k", "$word problem body", $t], 'problems');
        $f['contract'][$k] = $ins("INSERT INTO contracts (contract_number, title, description, tenant_id) VALUES (?,?,?,?)",
                                  ["ZZGS-$tag-$k", "ZZgs contract $k", "$word contract body", $t], 'contracts');
        $f['project'][$k]  = $ins("INSERT INTO projects (name, summary, tenant_id) VALUES (?,?,?)",
                                  ["ZZgs project $k", "$word project body", $t], 'projects');
    }
    // A task with no company: the Default company's.
    $f['task']['null'] = $ins("INSERT INTO tasks (title, description, created_by_id, tenant_id) VALUES (?,?,?,NULL)",
                              ['ZZgs task null', "$word null task", $creator], 'tasks');
    // A members-only project in A, owned by 'member'.
    $f['project']['private'] = $ins("INSERT INTO projects (name, summary, tenant_id, visibility, owner_analyst_id) VALUES (?,?,?, 'members', ?)",
                                    ['ZZgs private project', "$word private body", $f['tenant']['A'], $f['analyst']['member']], 'projects');

    foreach (['task', 'change', 'problem', 'contract', 'project'] as $type) {
        foreach ($f[$type] as $id) searchIndexRecord($conn, $type, $id);
    }

    // Knowledge: shared (NULL), company B, a draft, and an archived one whose
    // corpus row is left behind (as a stale index would).
    $art = function (string $title, ?int $tenant, int $published, int $archived) use ($conn, $creator, $word, $ins): int {
        return $ins("INSERT INTO knowledge_articles (title, body, author_id, is_published, is_archived, created_datetime, modified_datetime, tenant_id, audience)
                     VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, 'internal')",
                    [$title, "<p>$word article</p>", $creator, $published, $archived, $tenant], 'knowledge_articles');
    };
    $f['article']['shared']   = $art('ZZgs shared article', null, 1, 0);
    $f['article']['B']        = $art('ZZgs B article', $f['tenant']['B'], 1, 0);
    $f['article']['draft']    = $art('ZZgs draft article', null, 0, 0);
    $f['article']['archived'] = $art('ZZgs archived article', null, 1, 0);
    // A shared article on an access list that names only 'member'.
    $f['article']['restricted'] = $art('ZZgs restricted article', null, 1, 0);
    $conn->prepare("UPDATE knowledge_articles SET is_restricted = 1, inherit_permissions = 0 WHERE id = ?")
         ->execute([$f['article']['restricted']]);
    $conn->prepare("INSERT INTO knowledge_acl (object_type, object_id, principal_type, principal_id, created_datetime)
                    VALUES ('article', ?, 'analyst', ?, UTC_TIMESTAMP())")
         ->execute([$f['article']['restricted'], $f['analyst']['member']]);
    $f['made'][] = ['knowledge_acl', $f['article']['restricted']];   // removed by object_id
    if (function_exists('knowledgeAclResetCaches')) knowledgeAclResetCaches();

    foreach ($f['article'] as $id) searchIndexArticle($conn, $id);
    $conn->prepare("UPDATE knowledge_articles SET is_archived = 1 WHERE id = ?")->execute([$f['article']['archived']]);

    // Documents: on company A's task one live and one in the bin; on company
    // B's task one live (found across companies through its parent).
    $docs = ['live' => ['A', null], 'deleted' => ['A', gmdate('Y-m-d H:i:s')], 'B' => ['B', null]];
    foreach ($docs as $k => [$co, $del]) {
        $docId = $ins("INSERT INTO documents (title, tenant_id, deleted_datetime) VALUES (?, ?, ?)",
                      ["ZZgs $k document", $f['tenant'][$co], $del], 'documents');
        $conn->prepare("INSERT INTO document_links (document_id, parent_type, parent_id) VALUES (?, 'task', ?)")
             ->execute([$docId, $f['task'][$co]]);
        $f['made'][] = ['document_links', $docId];   // removed by document_id
        searchCorpusUpsert($conn, [
            'source_type' => SEARCH_SOURCE_DOCUMENT, 'source_id' => $docId,
            'tenant_id' => $f['tenant'][$co], 'tenant_scope' => SEARCH_SCOPE_COMPANY,
            'title' => "ZZgs $k document", 'body' => "$word document body",
        ]);
        $f['document'][$k] = $docId;
    }
    return $f;
}

/** Remove everything gsFixtures() made, and its corpus rows. */
function gsFixturesDrop(PDO $conn, array $f): void
{
    $types = ['tasks' => 'task', 'changes' => 'change', 'problems' => 'problem', 'contracts' => 'contract',
              'projects' => 'project', 'knowledge_articles' => SEARCH_SOURCE_KB_ARTICLE, 'documents' => SEARCH_SOURCE_DOCUMENT];
    foreach (array_reverse($f['made'] ?? []) as [$table, $id]) {
        try {
            if (isset($types[$table])) {
                $conn->prepare("DELETE FROM search_documents WHERE source_type = ? AND source_id = ?")->execute([$types[$table], $id]);
            }
            if ($table === 'document_links') {
                $conn->prepare("DELETE FROM document_links WHERE document_id = ?")->execute([$id]);
            } elseif ($table === 'knowledge_acl') {
                $conn->prepare("DELETE FROM knowledge_acl WHERE object_type = 'article' AND object_id = ?")->execute([$id]);
            } elseif ($table === 'analysts') {
                $conn->prepare("DELETE FROM analyst_tenant_access WHERE analyst_id = ?")->execute([$id]);
                $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
            } else {
                $conn->prepare("DELETE FROM `$table` WHERE id = ?")->execute([$id]);
            }
        } catch (Throwable $e) {
            echo "  (cleanup $table $id: " . $e->getMessage() . ")\n";
        }
    }
}

/** The "every company I can access" scope, built by hand - independent of searchScopeForAnalystAllCompanies(), so these tests do not share its mistakes. */
function gsAllCompaniesScope(PDO $conn, int $analystId, array $overrides = []): array
{
    $ids = getAccessibleTenantIds($conn, $analystId);
    return searchScopeForAnalyst($conn, $analystId, array_merge([
        'tenant_id'       => null,
        'tenant_ids'      => $ids,
        'include_default' => in_array(getDefaultTenantId($conn), $ids, true),
        'require_ticket'  => false,
    ], $overrides));
}

/** Does a search with this scope return the record? (Looks in every group's hits.) */
function gsFinds(PDO $conn, array $scope, string $word, string $type, int $id): bool
{
    $res = searchCorpusQuery($conn, $word, $scope, ['limit' => 100]);
    foreach (($res['results'] ?? []) as $g) {
        foreach (($g['hits'] ?? []) as $h) {
            if ($h['source_type'] === $type && (int)$h['source_id'] === $id) return true;
        }
    }
    return false;
}
