<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Recycle-bin tag payloads and article visibility against a real test database.
 * FREEITSM_TEST_DATABASE=<configured database> php tests/knowledge-recycle-tags.php
 * All ZZ fixtures are rolled back; retention cleanup is excluded because it can delete files.
 */
$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/knowledge/visibility.php';
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    fwrite(STDERR, "Set FREEITSM_TEST_DATABASE to the configured test database.\n");
    exit(1);
}
// Run the actual read adapter without its HTTP bootstrap or unrelated destructive retention job.
function purgeExpired($conn) {}
function getRetentionDays($conn) { return 0; }
$source = file_get_contents($root . '/api/knowledge/knowledge_archive.php');
if (!preg_match('/^function handleList\([^\n]*\).*?^\}/ms', $source, $match)) throw new RuntimeException('Cannot find handleList');
eval($match[0]);
$pass = 0;
$fail = 0;
$check = function ($label, $ok) use (&$pass, &$fail) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    $ok ? $pass++ : $fail++;
};
$conn->beginTransaction();
try {
    $prefix = 'zzrecycletags' . bin2hex(random_bytes(5));
    $conn->prepare("INSERT INTO analysts (username,password_hash,full_name,email,is_active,is_admin,can_access_all_modules,can_access_all_tenants) VALUES (?,'!','ZZ Reader',?,1,0,1,1)")
        ->execute([$prefix, $prefix . '@example.invalid']);
    $actor = (int)$conn->lastInsertId();
    $_SESSION = ['analyst_id' => $actor];
    knowledgeAclResetCaches();
    $article = function ($archived, $restricted = 0) use ($conn, $actor, $prefix) {
        $conn->prepare("INSERT INTO knowledge_articles (title,body,author_id,is_archived,is_published,archived_datetime,audience,inherit_permissions,is_restricted) VALUES (?,'<p>ZZ</p>',?,?,1,UTC_TIMESTAMP(),'internal',0,?)")
            ->execute(['ZZ ' . $prefix, $actor, $archived, $restricted]);
        return (int)$conn->lastInsertId();
    };
    $tag = function ($articleId, $name) use ($conn, $prefix) {
        $conn->prepare('INSERT INTO knowledge_tags (name) VALUES (?)')->execute([$prefix . ' ' . $name]);
        $id = (int)$conn->lastInsertId();
        $conn->prepare('INSERT INTO knowledge_article_tags (article_id,tag_id) VALUES (?,?)')->execute([$articleId, $id]);
        return $id;
    };
    $tagged = $article(1);
    $untagged = $article(1);
    $hidden = $article(1, 1);
    $live = $article(0);
    $alpha = $tag($tagged, 'Alpha, Grüße');
    $quoted = $tag($tagged, '<quoted> & "tag"');
    $hiddenTag = $tag($hidden, 'Hidden');
    $tag($live, 'Live');
    ob_start();
    try { handleList($conn); $result = json_decode(ob_get_contents(), true); }
    finally { ob_end_clean(); }
    $rows = array_column($result['articles'] ?? [], null, 'id');
    $check('archived articles with and without tags are returned', isset($rows[$tagged], $rows[$untagged]));
    $actual = array_column($rows[$tagged]['tags'] ?? [], 'name', 'id');
    $check('all tag IDs and exact names reach the recycle-bin payload', count($actual) === 2
        && ($actual[$alpha] ?? null) === $prefix . ' Alpha, Grüße'
        && ($actual[$quoted] ?? null) === $prefix . ' <quoted> & "tag"');
    $check('untagged archived articles have an empty tag array', isset($rows[$untagged]['tags']) && $rows[$untagged]['tags'] === []);
    $check('restricted archived articles and their tags stay hidden', !isset($rows[$hidden]) && strpos(json_encode($result), $prefix . ' Hidden') === false);
    $check('live articles are not added to the recycle bin', !isset($rows[$live]));
} catch (Throwable $e) {
    $check($e->getMessage(), false);
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    knowledgeAclResetCaches();
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
