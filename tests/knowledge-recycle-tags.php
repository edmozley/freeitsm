<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Knowledge recycle bin: every archived article carries its tags (PR #517).
 *
 *   FREEITSM_TEST_DATABASE=<configured db> FREEITSM_TEST_URL=http://localhost/<test install> php tests/knowledge-recycle-tags.php
 *
 * 1. KnowledgeService::tagsForArticles() - exact ids and names, name order, nothing
 *    for an untagged article or an id it was not given.
 * 2. The real endpoint (api/knowledge/knowledge_archive.php?action=list) as a ZZ
 *    analyst who is not an administrator: archived articles with and without tags,
 *    a restricted archived article and its tag left out, a live article not in the bin.
 *
 * Writes ZZ rows (committed, because the endpoint reads them over HTTP) and removes
 * them in a finally block by the ids it got back. Run it on a TEST install only.
 * Control: without the tags lines in knowledge_archive.php the endpoint checks fail.
 *
 * TRAP: never eval() a function out of an endpoint file to test it. The first version
 * of this test did, and it broke on any reformatting of the file and skipped the
 * endpoint's own bootstrap. Test the service function, and the endpoint over HTTP.
 */
$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/tenancy.php';
require_once $root . '/includes/services/knowledge.php';

$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    fwrite(STDERR, "Set FREEITSM_TEST_DATABASE to the configured TEST database.\n");
    exit(1);
}
$base = rtrim(getenv('FREEITSM_TEST_URL') ?: ('http://localhost/' . basename($root)), '/') . '/';
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: (ini_get('session.save_path') ?: 'c:/wamp64/tmp'), '/\\');

$pass = 0; $fail = 0;
/**
 * Records and prints one PASS or FAIL line.
 *
 * @param string $label  what is being checked
 * @param bool $ok  true when it passed
 * @param string $detail  shown after a failure
 */
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . ($ok || $detail === '' ? '' : "  <- $detail") . "\n";
    $ok ? $pass++ : $fail++;
}

echo "\nKnowledge recycle bin: tags\n" . str_repeat('=', 60) . "\n";
$prefix = 'zzrbtags' . bin2hex(random_bytes(4));
$made = ['analyst' => 0, 'articles' => [], 'tags' => []];
$sid = '';
try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants)
                    VALUES (?, '!', 'ZZ Reader', ?, 1, 0, 1, 1)")->execute([$prefix, $prefix . '@example.invalid']);
    $made['analyst'] = $actor = (int)$conn->lastInsertId();

    $article = function (int $archived, int $restricted = 0) use ($conn, $actor, $prefix, &$made): int {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_archived, is_published, archived_datetime, audience, inherit_permissions, is_restricted)
                        VALUES (?, '<p>ZZ</p>', ?, ?, 1, UTC_TIMESTAMP(), 'internal', 0, ?)")
             ->execute(['ZZ ' . $prefix, $actor, $archived, $restricted]);
        return $made['articles'][] = (int)$conn->lastInsertId();
    };
    $tag = function (int $articleId, string $name) use ($conn, $prefix, &$made): int {
        $conn->prepare("INSERT INTO knowledge_tags (name) VALUES (?)")->execute([$prefix . ' ' . $name]);
        $id = $made['tags'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO knowledge_article_tags (article_id, tag_id) VALUES (?, ?)")->execute([$articleId, $id]);
        return $id;
    };
    $tagged = $article(1); $untagged = $article(1); $hidden = $article(1, 1); $live = $article(0);
    $beta  = $tag($tagged, 'Beta <quoted> & "tag"');
    $alpha = $tag($tagged, 'Alpha, Grüße');
    $tag($hidden, 'Hidden');
    $tag($live, 'Live');

    echo "\nKnowledgeService::tagsForArticles()\n";
    $by = KnowledgeService::tagsForArticles($conn, [$tagged, $untagged, (string)$tagged]);
    check('the tagged article gets both tags, exact ids and names, in name order',
        ($by[$tagged] ?? null) === [['id' => $alpha, 'name' => "$prefix Alpha, Grüße"], ['id' => $beta, 'name' => "$prefix Beta <quoted> & \"tag\""]],
        json_encode($by[$tagged] ?? null));
    check('an untagged article is absent (callers default it to [])', !isset($by[$untagged]));
    check('only the ids it was given: the hidden and live articles are not read', !isset($by[$hidden]) && !isset($by[$live]));
    check('no ids, no query and no tags', KnowledgeService::tagsForArticles($conn, []) === []);

    echo "\nThe endpoint, as a ZZ analyst who is not an administrator\n";
    $sid = 'zzrb' . bin2hex(random_bytes(8));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $actor . ';analyst_name|s:9:"ZZ Reader";csrf_token|s:64:"' . str_repeat('a', 64) . '";');
    $ch = curl_init($base . 'api/knowledge/knowledge_archive.php?action=list');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sid, CURLOPT_TIMEOUT => 30]);
    $raw = (string)curl_exec($ch);
    curl_close($ch);
    $res = json_decode($raw, true) ?: [];
    check('the endpoint answers', !empty($res['success']), substr($raw, 0, 200));
    $rows = array_column($res['articles'] ?? [], null, 'id');
    check('archived articles with and without tags are listed', isset($rows[$tagged], $rows[$untagged]));
    check('the tagged one carries both tags, in name order',
        array_column($rows[$tagged]['tags'] ?? [], 'name') === ["$prefix Alpha, Grüße", "$prefix Beta <quoted> & \"tag\""], json_encode($rows[$tagged]['tags'] ?? null));
    check('the untagged one has an empty list', ($rows[$untagged]['tags'] ?? null) === []);
    check('a restricted archived article and its tag stay hidden', !isset($rows[$hidden]) && strpos($raw, "$prefix Hidden") === false);
    check('a live article is not in the recycle bin', !isset($rows[$live]) && strpos($raw, "$prefix Live") === false);
} catch (Throwable $e) {
    check('ran without an error', false, $e->getMessage());
} finally {
    if ($sid) @unlink("$sessDir/sess_$sid");
    if ($made['articles']) {
        $in = implode(',', $made['articles']);
        $conn->exec("DELETE FROM knowledge_article_tags WHERE article_id IN ($in)");
        $conn->exec("DELETE FROM knowledge_articles WHERE id IN ($in)");
    }
    if ($made['tags']) $conn->exec("DELETE FROM knowledge_tags WHERE id IN (" . implode(',', $made['tags']) . ")");
    if ($made['analyst']) $conn->exec("DELETE FROM analysts WHERE id = " . (int)$made['analyst']);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
