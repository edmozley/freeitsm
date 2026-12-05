<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Knowledge search ranked by the full-text corpus (GH #477).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/knowledge-search-ranked.php
 *
 * Through the real api/knowledge/knowledge_articles.php as a signed-in analyst,
 * over three ZZ477 articles (indexed with searchIndexArticle(), removed at the end):
 *   - two words find an article that has both, in either order (LIKE needed them
 *     side by side);
 *   - a title hit is ranked above a body-only mention;
 *   - a word that only appears inside the article's HTML (an attribute) does not match;
 *   - each row carries an excerpt from the text, and the response the words to highlight;
 *   - a tag filter alone still works (no ranking needed);
 *   - control: with the corpus unusable for the input (a one-letter word) the old LIKE
 *     search still answers instead of an empty list.
 *
 * @wiki Knowledge-Reading-and-Lists-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/search/indexer.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nKnowledge: search results ranked (GH #477)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes articles (and removes them).\n");
}
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sid = 'zz477' . bin2hex(random_bytes(6));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zz477";is_admin|i:1;csrf_token|s:1:"x";');
$get = function (string $qs) use ($url, $sid): array {
    $ch = curl_init("$url/api/knowledge/knowledge_articles.php?$qs");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30]);
    $body = (string)curl_exec($ch);
    return json_decode($body, true) ?: ['raw' => substr($body, 0, 300)];
};
$ids = fn(array $r) => array_map(fn($a) => (int)$a['id'], array_filter($r['articles'] ?? [], fn($a) => str_starts_with($a['title'], 'ZZ477')));

$made = [];
try {
    $mk = function (string $title, string $body) use ($conn, $admin, &$made): int {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, created_datetime, modified_datetime) VALUES (?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute([$title, $body, $admin]);
        $id = (int)$conn->lastInsertId();
        $made[] = $id;
        searchIndexArticle($conn, $id);
        return $id;
    };
    $inTitle = $mk('ZZ477 Zebrafax scanner setup', '<p>How to set the device up for the office.</p>');
    $inBody  = $mk('ZZ477 Office kit overview', '<p>The zebrafax sits beside the kettle. Ask facilities about the scanner.</p>');
    $inHtml  = $mk('ZZ477 Logo guidance', '<p><img alt="logo" src="zebrafax-logo.png"> Use the logo on letters.</p>');

    $r = $get('search=' . urlencode('scanner zebrafax'));
    ok('the search is ranked by the corpus', !empty($r['ranked']), json_encode(array_slice($r, 0, 3)));
    $found = $ids($r);
    ok('two words in either order find both articles', in_array($inTitle, $found, true) && in_array($inBody, $found, true), json_encode($found));
    ok('the title hit comes first', ($found[0] ?? 0) === $inTitle, json_encode($found));
    $one = $get('search=zebrafax');
    ok('a word only inside the HTML (an image address) does not match', !in_array($inHtml, $ids($one), true), json_encode($ids($one)));
    $row = array_values(array_filter($one['articles'] ?? [], fn($a) => (int)$a['id'] === $inBody))[0] ?? [];
    ok('a row carries an excerpt from the text, around the hit', isset($row['excerpt']) && stripos($row['excerpt'], 'zebrafax') !== false && !str_contains($row['excerpt'], '<p>'), json_encode($row['excerpt'] ?? null));
    ok('the response names the words to highlight', in_array('zebrafax', array_map('strtolower', $one['terms'] ?? []), true), json_encode($one['terms'] ?? null));

    $conn->exec("INSERT INTO knowledge_tags (name) VALUES ('zz477tag')");
    $tag = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO knowledge_article_tags (article_id, tag_id) VALUES (?, ?)")->execute([$inBody, $tag]);
    $t = $get('tags=' . $tag);
    ok('a tag filter alone lists only that tag\'s article', $ids($t) === [$inBody] && empty($t['ranked']), json_encode($ids($t)));
    $conn->prepare("DELETE FROM knowledge_article_tags WHERE tag_id = ?")->execute([$tag]);
    $conn->prepare("DELETE FROM knowledge_tags WHERE id = ?")->execute([$tag]);

    $short = $get('search=' . urlencode('ZZ477 O'));
    ok('control: input the corpus cannot use falls back to the old search, not to nothing', is_array($short['articles'] ?? null) && !empty($short['success']), json_encode(array_slice($short, 0, 2)));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made as $id) {
        $conn->prepare("DELETE FROM search_documents WHERE source_type = 'kb_article' AND source_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM knowledge_articles WHERE id = ?")->execute([$id]);
    }
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZ477%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
