<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 2 - Knowledge (wiki MCP-Expansion-Design): reviews_due over
 * KnowledgeService::reviewsDueFor() - the Review tab's rule (live articles, companies,
 * access lists), the reader's companies narrowed, never widened.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-knowledge-reviews.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts and ZZ
 * articles (one restricted to one analyst); all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/knowledge.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 600)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMR' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'articles' => []];
try {
    foreach (['A', 'B'] as $x) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $x", strtolower("$tag-$x")]);
        $made['tenants'][$x] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));
    $mk = function (string $who, int $all) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $all]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $d = fn(string $rel) => date('Y-m-d', strtotime($rel));
    $art = function (string $title, int $tenant, int $owner, ?string $review, array $x = []) use ($conn, $tag, $full, &$made): int {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, owner_id, next_review_date, is_published, is_archived, tenant_id, is_restricted, inherit_permissions)
                        VALUES (?, '<p>ZZ</p>', ?, ?, ?, ?, ?, ?, ?, ?)")
             ->execute(["$tag $title", $full, $owner, $review, $x['published'] ?? 1, $x['archived'] ?? 0, $tenant, (int)!empty($x['restricted']), empty($x['restricted']) ? 1 : 0]);
        return $made['articles'][$title] = (int)$conn->lastInsertId();
    };
    $art('Mine overdue', $A, $onlyA, $d('-10 days'));
    $art('Mine soon', $A, $onlyA, $d('+5 days'));
    $art('Mine far', $A, $onlyA, $d('+100 days'));
    $art('Mine no date', $A, $onlyA, null);
    $art('Mine draft overdue', $A, $onlyA, $d('-3 days'), ['published' => 0]);
    $art('Mine archived overdue', $A, $onlyA, $d('-3 days'), ['archived' => 1]);
    $art('Theirs overdue', $A, $full, $d('-2 days'));
    $art('Company B overdue', $B, $full, $d('-4 days'));
    $secret = $art('Restricted overdue', $A, $full, $d('-1 days'), ['restricted' => 1]);
    $conn->prepare("INSERT INTO knowledge_acl (object_type, object_id, principal_type, principal_id) VALUES ('article', ?, 'analyst', ?)")->execute([$secret, $full]);

    // onlyA's key as MCP hands it over: the effective scope, its analyst's companies
    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nreviews_due - mine (the default)\n";
    $r = mcpToolReviewsDue($conn, [], $onlyA, $key($onlyA, [$A]));
    ok('overdue listed under overdue, the soon one under due', (bool)preg_match('/overdue for review.*\n- #\d+ "' . preg_quote("$tag Mine overdue", '/') . '"/', $r) && (bool)preg_match('/due in the next 30 days:\n- #\d+ "' . preg_quote("$tag Mine soon", '/') . '"/', $r), $r);
    ok('not the far one, a draft or an archived one', !str_contains($r, "$tag Mine far") && !str_contains($r, "$tag Mine draft") && !str_contains($r, "$tag Mine archived"), $r);
    ok("not someone else's", !str_contains($r, "$tag Theirs overdue"), $r);
    ok('the no-date one counted', (bool)preg_match('/\d+ published article\(s\) you own have no review date/', $r), $r);
    ok('days 120 includes the far one', str_contains(mcpToolReviewsDue($conn, ['days' => 120], $onlyA, $key($onlyA, [$A])), "$tag Mine far"));

    echo "\nreviews_due - all\n";
    $r = mcpToolReviewsDue($conn, ['whose' => 'all'], $onlyA, $key($onlyA, [$A]));
    ok("someone else's, with its owner", str_contains($r, "$tag Theirs overdue") && str_contains($r, 'owner ZZ full'), $r);
    ok('an A-only analyst: not company B', !str_contains($r, "$tag Company B overdue"), $r);
    ok('nor an article restricted to someone else', !str_contains($r, "$tag Restricted overdue"), $r);
    $r = mcpToolReviewsDue($conn, ['whose' => 'all'], $full, $key($full, null));
    ok('POSITIVE CONTROL: the all-companies analyst on its access list sees both', str_contains($r, "$tag Company B overdue") && str_contains($r, "$tag Restricted overdue"), $r);
    ok('a key narrowed to A: not company B', !str_contains(mcpToolReviewsDue($conn, ['whose' => 'all'], $full, $key($full, [$A])), "$tag Company B overdue"));
    ok('a scope naming B for an A-only analyst does not widen', !str_contains(mcpToolReviewsDue($conn, ['whose' => 'all'], $onlyA, $key($onlyA, [$B])), "$tag Company B overdue"));

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('reviews_due: Knowledge module, company safe, not sensitive', ($t['reviews_due']['module'] ?? '') === 'knowledge' && !empty($t['reviews_due']['company_safe']) && empty($t['reviews_due']['sensitive']));
    ok('offered to a company-limited key', mcpToolAllowed($conn, $key($full, [$A]), $t['reviews_due']));
    ok('Talk has it', mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t['reviews_due']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['articles'] as $id) {
        $conn->prepare("DELETE FROM knowledge_acl WHERE object_type = 'article' AND object_id = ?")->execute([$id]);
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'knowledge' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM knowledge_articles WHERE id = ?')->execute([$id]);
    }
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
