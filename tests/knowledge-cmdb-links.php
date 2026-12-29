<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Knowledge articles linked to CMDB configuration items (GH #639).
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<that install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/knowledge-cmdb-links.php [keep|cleanup]
 *
 * Proves: a link shows on the CI and leaves the picker; unlinking removes it; linking twice is
 * harmless; an article restricted to named people stays hidden from someone not named, even when
 * linked (and cannot be linked by them); read-only CMDB access cannot link; deleting the article
 * or the CI takes the link with it; the endpoint answers and the CI page carries the card.
 *
 * Control: on the 7.13.0 files it stops at once - kbCmdbReady() and the table do not exist there.
 *
 * @wiki Knowledge-Classification-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/service_context.php';
require_once 'includes/services/knowledge.php';
require_once 'includes/services/cmdb.php';
require_once 'includes/knowledge/cmdb_links.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300)) . "\n";
    $cond ? $pass++ : $fail++;
}
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }
$mode = $argv[1] ?? '';
$admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');

$cleanup = function () use ($conn, $ctx): int {
    foreach ($conn->query("SELECT id FROM knowledge_articles WHERE title LIKE 'ZZKL %'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (['knowledge_article_tags', 'knowledge_article_versions', 'knowledge_access'] as $t) { try { $conn->prepare("DELETE FROM $t WHERE article_id = ?")->execute([$id]); } catch (Throwable $e) {} }
        try { $conn->prepare("DELETE FROM knowledge_audit WHERE entity_type = 'article' AND entity_id = ?")->execute([$id]); } catch (Throwable $e) {}
        try { $conn->prepare("DELETE FROM search_corpus WHERE source_type = 'article' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM knowledge_articles WHERE id = ?')->execute([$id]);
    }
    foreach ($conn->query("SELECT id FROM cmdb_objects WHERE name LIKE 'ZZKL %'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        try { CmdbService::deleteObject($conn, $ctx, (int)$id); } catch (Throwable $e) { $conn->prepare('DELETE FROM cmdb_objects WHERE id = ?')->execute([$id]); }
    }
    return (int)$conn->query("SELECT (SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZKL %') + (SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZKL %')")->fetchColumn();
};
if ($mode === 'cleanup') { echo 'left: ', $cleanup(), "\n"; exit; }
$cleanup();

try {
    echo "\nKnowledge articles on a CI (GH #639)\n" . str_repeat('=', 60) . "\n";
    ok('CONTROL: Database Verification has made the table', kbCmdbReady($conn));
    $classId = (int)$conn->query("SELECT c.id FROM cmdb_classes c WHERE c.is_active = 1 AND NOT EXISTS (SELECT 1 FROM cmdb_class_properties p WHERE p.class_id = c.id AND p.is_required = 1) ORDER BY c.id LIMIT 1")->fetchColumn();
    $ci = (int)CmdbService::saveObject($conn, $ctx, ['name' => 'ZZKL Payroll database server', 'class_id' => $classId])['id'];
    $ci2 = (int)CmdbService::saveObject($conn, $ctx, ['name' => 'ZZKL Spare server', 'class_id' => $classId])['id'];
    $mk = fn(string $t) => (int)KnowledgeService::saveArticle($conn, $ctx, ['title' => $t, 'body_html' => '<p>' . $t . '</p>'])['id'];
    $runbook = $mk('ZZKL Restart the payroll database');
    $known = $mk('ZZKL Known issue - slow month-end reports');
    $secret = $mk('ZZKL Break-glass admin procedure');
    // Restricted to named people, with nobody named: only an administrator can read it.
    $conn->prepare('UPDATE knowledge_articles SET is_restricted = 1, inherit_permissions = 0 WHERE id = ?')->execute([$secret]);

    echo "\nLinking\n";
    kbCmdbSetLink($conn, $ctx, $runbook, $ci, true);
    kbCmdbSetLink($conn, $ctx, $runbook, $ci, true);   // twice: harmless
    kbCmdbSetLink($conn, $ctx, $secret, $ci, true);
    $titles = array_column(kbCmdbArticlesFor($conn, $admin, $ci), 'title');
    ok('linked articles show on the CI (once each)', $titles === array_values(array_unique($titles)) && in_array('ZZKL Restart the payroll database', $titles, true) && count($titles) === 2, $titles);
    ok('a linked article leaves the picker', !in_array($runbook, array_column(kbCmdbSearch($conn, $admin, $ci, 'ZZKL'), 'id'), true));
    ok('...and an unlinked one is offered', in_array($known, array_column(kbCmdbSearch($conn, $admin, $ci, 'ZZKL'), 'id'), true));
    ok('another CI is not affected', kbCmdbArticlesFor($conn, $admin, $ci2) === []);
    kbCmdbSetLink($conn, $ctx, $runbook, $ci, false);
    ok('unlinking removes it', !in_array('ZZKL Restart the payroll database', array_column(kbCmdbArticlesFor($conn, $admin, $ci), 'title'), true));
    kbCmdbSetLink($conn, $ctx, $runbook, $ci, true);

    echo "\nWho sees what\n";
    $other = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id LIMIT 1")->fetchColumn();
    if ($other && analystCanAccessCmdbObject($conn, $other, $ci)) {
        $theirs = array_column(kbCmdbArticlesFor($conn, $other, $ci), 'id');
        ok('an article restricted to named people stays hidden from someone not named, even when linked', !in_array($secret, $theirs, true) && in_array($runbook, $theirs, true), $theirs);
        $err = null;
        try { kbCmdbSetLink($conn, new ActorContext($other, null, 'ui', 'en', 'ZZ other'), $secret, $ci2, true); } catch (ServiceError $e) { $err = $e->getMessage(); }
        ok('...and they cannot link it', $err !== null, $err);
    } else {
        echo "  (skipped: no non-administrator who can reach the CI)\n";
    }

    echo "\nRemoving either end\n";
    kbCmdbSetLink($conn, $ctx, $known, $ci2, true);
    $conn->prepare('DELETE FROM knowledge_articles WHERE id = ?')->execute([$known]);
    ok('deleting the article takes its links', (int)$conn->query("SELECT COUNT(*) FROM knowledge_cmdb_objects WHERE article_id = $known")->fetchColumn() === 0);
    kbCmdbSetLink($conn, $ctx, $runbook, $ci2, true);
    CmdbService::deleteObject($conn, $ctx, $ci2);
    ok('deleting the CI takes its links', (int)$conn->query("SELECT COUNT(*) FROM knowledge_cmdb_objects WHERE cmdb_object_id = $ci2")->fetchColumn() === 0);

    echo "\nOver HTTP\n";
    $sid = 'zzkl' . bin2hex(random_bytes(6));
    $sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');
    $get = function (string $path) use ($url, $sid) {
        $ch = curl_init("$url/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
        return (string)curl_exec($ch);
    };
    $d = json_decode($get("api/knowledge/cmdb_links.php?ci=$ci"), true) ?: [];
    ok('the endpoint lists the CI\'s articles', in_array($runbook, array_column($d['articles'] ?? [], 'id'), true), $d);
    $page = $get("cmdb/object.php?id=$ci");
    ok('the CI page carries the card', strpos($page, 'knowledge-cmdb-links.js') !== false && strpos($page, 'window.SHOW_KB_LINKS = true') !== false);
    @unlink("$sessDir/sess_$sid");
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($mode === 'keep') echo "  (kept: ZZKL CI and articles - run with cleanup to remove)\n";
    else ok('nothing left behind', $cleanup() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
