<?php
/* 🔴 NEVER OVER THE WEB - it writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A members-only project's documents are listed only to the people who may open
 * the project.
 *
 * The documents registry has two rules per parent type: 'can' (may you HAVE this
 * document - download, preview) and 'filter' / 'companies' (which documents a
 * LIST may show - search, the documents finder). For projects the list rules
 * checked the company only, so a document on a members-only project showed its
 * title and a snippet of its text to colleagues outside the project, though
 * 'can' refused the download. Found reviewing PR #537 (Global Search), which
 * added the 'companies' rule beside 'filter'.
 *
 * Every denial has a positive control: the owner sees the same document through
 * the same query.
 *
 * Run:  php tests/document-project-members.php
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/documents.php';
require_once 'includes/search/search.php';
require_once 'includes/search/documents_index.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pass = 0; $fail = 0;
function check(string $label, bool $got, bool $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; }
    else { $fail++; echo "  FAIL $label  (got " . var_export($got, true) . ", want " . var_export($want, true) . ")\n"; }
}

/** Is the document in the list a filter builds - through the 'filter' rule, or the 'companies' rule when ids are given? */
function listed(PDO $conn, int $analystId, int $docId, ?array $companyIds = null): bool {
    [$sql, $params] = documentVisibilityClause($conn, $analystId, null, 'd', $companyIds);
    $st = $conn->prepare("SELECT COUNT(*) FROM documents d WHERE d.id = ? $sql");
    $st->execute(array_merge([$docId], $params));
    return (int)$st->fetchColumn() > 0;
}

/** Does a corpus search as this analyst return the document? */
function searched(PDO $conn, int $analystId, string $term, int $docId): bool {
    $scope = searchScopeForAnalyst($conn, $analystId, ['require_ticket' => false]);
    $res = searchCorpusQuery($conn, $term, $scope, ['limit' => 50]);
    foreach (($res['results'] ?? []) as $group) {
        foreach (($group['hits'] ?? [$group]) as $h) {
            if (($h['source_type'] ?? '') === SEARCH_SOURCE_DOCUMENT && (int)($h['source_id'] ?? 0) === $docId) return true;
        }
    }
    return false;
}

$tag = 'zzdpm' . bin2hex(random_bytes(3));
$term = 'zzqxprojectmembersword';
$made = ['analysts' => [], 'projects' => [], 'documents' => []];

try {
    $mk = function (string $who) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, 1, UTC_TIMESTAMP())")
             ->execute(["$tag$who", "ZZ $who", "$tag$who@example.invalid"]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $owner = $mk('owner');
    $other = $mk('other');

    $conn->prepare("INSERT INTO projects (name, summary, visibility, owner_analyst_id, created_by_id) VALUES (?, 'ZZ', 'members', ?, ?)")
         ->execute(["ZZ members-only $tag", $owner, $owner]);
    $private = $made['projects'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO projects (name, summary, visibility, owner_analyst_id, created_by_id) VALUES (?, 'ZZ', 'everyone', ?, ?)")
         ->execute(["ZZ open $tag", $owner, $owner]);
    $open = $made['projects'][] = (int)$conn->lastInsertId();

    $doc = function (int $projectId, string $title) use ($conn, $owner, $term, &$made): int {
        $conn->prepare("INSERT INTO documents (kind, title, description, uploaded_by_id) VALUES ('link', ?, ?, ?)")
             ->execute([$title, "Plan text with $term inside", $owner]);
        $id = $made['documents'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO document_links (document_id, parent_type, parent_id, linked_by_id) VALUES (?, 'project', ?, ?)")
             ->execute([$id, $projectId, $owner]);
        searchIndexDocument($conn, $id);
        return $id;
    };
    $privateDoc = $doc($private, 'ZZ private plan');
    $openDoc    = $doc($open, 'ZZ open plan');

    $companies = isMultiTenant($conn) ? getAccessibleTenantIds($conn, $other) : [getDefaultTenantId($conn)];

    echo "A members-only project's document\n";
    check('POSITIVE CONTROL: the owner may download it', documentCanView($conn, $owner, null, $privateDoc), true);
    check('a colleague outside the project may not download it', documentCanView($conn, $other, null, $privateDoc), false);
    check('POSITIVE CONTROL: the owner sees it in a list', listed($conn, $owner, $privateDoc), true);
    check('a colleague outside the project does not see it in a list', listed($conn, $other, $privateDoc), false);
    check('POSITIVE CONTROL: the owner sees it in a list across companies', listed($conn, $owner, $privateDoc, $companies), true);
    check('a colleague does not see it in a list across companies', listed($conn, $other, $privateDoc, $companies), false);
    check('POSITIVE CONTROL: the owner finds it in search', searched($conn, $owner, $term, $privateDoc), true);
    check('a colleague does not find it in search', searched($conn, $other, $term, $privateDoc), false);

    echo "\nA document on a project open to everyone\n";
    check('the colleague sees it in a list', listed($conn, $other, $openDoc), true);
    check('the colleague finds it in search', searched($conn, $other, $term, $openDoc), true);

    echo "\nList and download agree\n";
    foreach ([[$owner, 'owner'], [$other, 'colleague']] as [$who, $name]) {
        foreach ([[$privateDoc, 'private'], [$openDoc, 'open']] as [$d, $dn]) {
            check("$name / $dn: listed === downloadable", listed($conn, $who, $d) === documentCanView($conn, $who, null, $d), true);
        }
    }
} finally {
    foreach ($made['documents'] as $id) {
        $conn->prepare("DELETE FROM document_links WHERE document_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM search_documents WHERE source_type = ? AND source_id = ?")->execute([SEARCH_SOURCE_DOCUMENT, $id]);
        $conn->prepare("DELETE FROM documents WHERE id = ?")->execute([$id]);
    }
    foreach ($made['projects'] as $id) $conn->prepare("DELETE FROM projects WHERE id = ?")->execute([$id]);
    foreach ($made['analysts'] as $id) $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
