<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Knowledge governance (GH #640): information classification, the version in the list, finding a
 * tag, and the audience / permissions wording.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<that install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/knowledge-classification.php
 *       [keep]  leave the ZZKC articles and switch classification on (for screenshots)   [cleanup]  undo that
 *
 * Proves: classification is off until switched on (the list filter does nothing while off); an
 * article saves with a classification, refuses an unknown or switched-off one but keeps its own
 * when that is switched off, and is left alone by a save that does not send one; the list carries
 * classification_id and version and filters by a classification or "none"; a classification in
 * use cannot be deleted, an unused one can, a duplicate name is refused; a classification never
 * changes who can read an article; the page has the tag search, the classification controls and
 * the permissions note. Restores the setting it found.
 *
 * Control: on the 7.13.0 files it stops at once - kbClassReady(), the table, the column and the
 * endpoint do not exist there.
 *
 * @wiki Knowledge-Classification-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/service_context.php';
require_once 'includes/services/knowledge.php';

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

$setting = fn() => $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_classification_on'")->fetchColumn();
$setOn = function ($v) use ($conn) {
    if ($v === false) { $conn->exec("DELETE FROM system_settings WHERE setting_key = 'knowledge_classification_on'"); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('knowledge_classification_on', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$v]);
};
$cleanup = function () use ($conn): int {
    foreach ($conn->query("SELECT id FROM knowledge_articles WHERE title LIKE 'ZZKC %'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (['knowledge_article_tags', 'knowledge_article_versions', 'knowledge_audit'] as $t) {
            try { $conn->prepare("DELETE FROM $t WHERE " . ($t === 'knowledge_audit' ? "entity_type = 'article' AND entity_id" : 'article_id') . " = ?")->execute([$id]); } catch (Throwable $e) {}
        }
        try { $conn->prepare("DELETE FROM search_corpus WHERE source_type = 'article' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM knowledge_articles WHERE id = ?')->execute([$id]);
    }
    $conn->exec("DELETE FROM knowledge_tags WHERE name LIKE 'zzkc-%'");
    $conn->exec("DELETE FROM knowledge_classifications WHERE name LIKE 'ZZKC %'");
    return (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZKC %'")->fetchColumn();
};
if ($mode === 'cleanup') { $setOn('0'); echo 'left: ', $cleanup(), "\n"; exit; }
$cleanup();
$before = $setting();

try {
    echo "\nKnowledge classification (GH #640)\n" . str_repeat('=', 60) . "\n";
    ok('CONTROL: Database Verification has made the table and the column', kbClassReady($conn));
    $ids = array_column(kbClassList($conn), 'id', 'name');
    ok('the four starter classifications are there', isset($ids['Public'], $ids['Internal'], $ids['Confidential'], $ids['Restricted']), array_keys($ids));
    $setOn('0');
    ok('off: kbClassOn() says so', !kbClassOn($conn));

    $tags = array_map(fn($n) => 'zzkc-' . $n, ['backup', 'dns', 'email', 'firewall', 'laptop', 'network', 'printer', 'server', 'vpn', 'wifi', 'windows', 'zoom']);
    $mk = function (string $title, array $extra = []) use ($conn, $ctx, $tags) {
        $r = KnowledgeService::saveArticle($conn, $ctx, $extra + ['title' => $title, 'body_html' => '<p>' . $title . ' - steps.</p>', 'tags' => array_slice($tags, 0, 3)]);   // $extra first: + keeps the LEFT keys
        return (int)$r['id'];
    };
    $a1 = $mk('ZZKC Restore a file from backup', ['classification_id' => $ids['Internal'], 'tags' => $tags]);
    $a2 = $mk('ZZKC Firewall rule change procedure', ['classification_id' => $ids['Confidential']]);
    $a3 = $mk('ZZKC How to connect to the wifi');
    $cls = fn(int $id) => $conn->query("SELECT classification_id FROM knowledge_articles WHERE id = $id")->fetchColumn();

    echo "\nSaving\n";
    ok('an article saves with a classification', (int)$cls($a1) === $ids['Internal'], $cls($a1));
    ok('one saved without stays unclassified', $cls($a3) === null);
    $err = null;
    try { KnowledgeService::saveArticle($conn, $ctx, ['id' => $a3, 'classification_id' => 999999]); } catch (ServiceError $e) { $err = $e->getMessage(); }
    ok('an unknown classification is refused', $err !== null);
    KnowledgeService::saveArticle($conn, $ctx, ['id' => $a1, 'title' => 'ZZKC Restore a file from backup']);
    ok('a save that does not send one leaves it alone', (int)$cls($a1) === $ids['Internal']);
    $off = kbClassSave($conn, ['name' => 'ZZKC Old level', 'colour' => 'purple', 'is_active' => 1]);
    KnowledgeService::saveArticle($conn, $ctx, ['id' => $a3, 'classification_id' => $off]);
    kbClassSave($conn, ['id' => $off, 'name' => 'ZZKC Old level', 'colour' => 'purple', 'is_active' => 0]);
    $err = null;
    try { KnowledgeService::saveArticle($conn, $ctx, ['id' => $a2, 'classification_id' => $off]); } catch (ServiceError $e) { $err = $e->getMessage(); }
    ok('a switched-off one cannot be given to another article', $err !== null);
    $kept = true;
    try { KnowledgeService::saveArticle($conn, $ctx, ['id' => $a3, 'title' => 'ZZKC How to connect to the wifi', 'classification_id' => $off]); } catch (ServiceError $e) { $kept = false; }
    ok('...but an article keeps its own when saved', $kept && (int)$cls($a3) === $off);

    echo "\nThe list\n";
    foreach ([$a1, $a2, $a3] as $id) KnowledgeService::finishSave($conn, ['id' => $id, 'title' => '', 'body_html' => '', 'event' => null], true);
    $sid = 'zzkc' . bin2hex(random_bytes(6));
    $sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');
    $get = function (string $path) use ($url, $sid) {
        $ch = curl_init("$url/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
        return (string)curl_exec($ch);
    };
    $list = fn(string $q = '') => array_values(array_filter(json_decode($get('api/knowledge/knowledge_articles.php?search=ZZKC&limit=50' . $q), true)['articles'] ?? [], fn($a) => strpos($a['title'], 'ZZKC') === 0));
    $all = $list();
    $row = array_values(array_filter($all, fn($a) => (int)$a['id'] === $a1))[0] ?? [];
    ok('the list carries the classification and the version', (int)($row['classification_id'] ?? 0) === $ids['Internal'] && (int)($row['version'] ?? 0) >= 1, $row);
    ok('while off, the classification filter does nothing', count($list('&classification=' . $ids['Confidential'])) === count($all), count($all));
    $setOn('1');
    $c = $list('&classification=' . $ids['Confidential']);
    ok('on: filter by a classification', count($c) === 1 && (int)$c[0]['id'] === $a2, array_column($c, 'title'));
    ok('a classification never changes who can read it (all three still listed)', count($list()) === 3);

    echo "\nManaging the list\n";
    $err = null;
    try { kbClassDelete($conn, $ids['Internal']); } catch (ServiceError $e) { $err = $e->getMessage(); }
    ok('one in use cannot be deleted', $err !== null && strpos($err, 'carry') !== false, $err);
    $unused = kbClassSave($conn, ['name' => 'ZZKC Unused', 'colour' => 'grey']);
    kbClassDelete($conn, $unused);
    ok('an unused one can', !in_array($unused, array_column(kbClassList($conn), 'id'), true));
    $err = null;
    try { kbClassSave($conn, ['name' => 'internal', 'colour' => 'blue']); } catch (ServiceError $e) { $err = $e->getMessage(); }
    ok('a duplicate name (any case) is refused', $err !== null);
    $err = null;
    try { kbClassSave($conn, ['name' => 'ZZKC Pink', 'colour' => 'pink']); } catch (ServiceError $e) { $err = $e->getMessage(); }
    ok('only the colours offered', $err !== null);
    $api = json_decode($get('api/knowledge/classifications.php'), true);
    ok('the endpoint lists them for the page', ($api['on'] ?? false) === true && count($api['classifications'] ?? []) >= 4, $api);

    echo "\nThe page\n";
    $page = $get('knowledge/');
    ok('the tag search, the classification filter and picker are on the page', strpos($page, 'id="kbTagSearch"') !== false && strpos($page, 'id="kbClassFilter"') !== false && strpos($page, 'id="articleClass"') !== false);
    ok('the audience field says how it combines with the permissions', strpos($page, 'Audience - who it can reach') !== false && strpos($page, 'id="kbPermAudienceNote"') !== false);
    @unlink("$sessDir/sess_$sid");
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($mode === 'keep') { $setOn('1'); echo "  (kept: ZZKC articles, classification switched on - run with cleanup to undo)\n"; }
    else {
        ok('nothing left behind', $cleanup() === 0);
        $setOn($before);
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
