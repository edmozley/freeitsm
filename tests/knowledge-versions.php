<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #465: an article's versions - list, open, restore, and the "keep a version on every
 * save" setting (KnowledgeService::listVersions / getVersion / restoreVersion / autoVersionOn).
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/knowledge-versions.php
 *
 * Makes a ZZ article and deletes it; the setting is put back as it was.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/encryption.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/knowledge.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
echo "Knowledge: versions (GH #465)\n";

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext(actorId: $admin, companyScope: null, source: 'ui', actorName: 'test');
$get = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_auto_version'");
$get->execute();
$settingBefore = $get->fetchColumn();
$setAuto = function (?string $v) use ($conn) {
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'knowledge_auto_version'");
    if ($v !== null) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('knowledge_auto_version', ?)")->execute([$v]);
};
// Saves without the embedding / workflow step: this checks versions, not AI.
$save = fn(array $in) => KnowledgeService::saveArticle($conn, $ctx, $in + ['processing' => 'suppress']);
$id = 0;
try {
    $setAuto(null);
    $id = (int)$save(['title' => 'ZZ465 one', 'body_html' => '<p>First text about printers.</p>', 'is_published' => 0])['id'];
    $save(['id' => $id, 'title' => 'ZZ465 two', 'body_html' => '<p>Second text about printers and toner.</p>', 'save_as_version' => true]);
    $save(['id' => $id, 'body_html' => '<p>Second text, edited without a version.</p>']);
    $list = KnowledgeService::listVersions($conn, $ctx, $id);
    ok('setting off: only "Save as new version" kept one - the current (2) and one saved (1)', array_column($list, 'version') === [2, 1] && $list[0]['is_current'] && !$list[1]['is_current'], $list);
    $v1 = KnowledgeService::getVersion($conn, $ctx, $id, 1);
    ok('version 1 is the text as it was before that save', $v1['title'] === 'ZZ465 one' && str_contains($v1['body_html'], 'First text'), $v1);
    $cur = KnowledgeService::getVersion($conn, $ctx, $id, 2);
    ok('the current version is the article itself', $cur['is_current'] && str_contains($cur['body_html'], 'edited without'), $cur);

    $r = KnowledgeService::restoreVersion($conn, $ctx, $id, 1);
    $art = $conn->query("SELECT title, body, version FROM knowledge_articles WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    ok('restore: version 1\'s title and text are back, as version 3', $art['title'] === 'ZZ465 one' && str_contains($art['body'], 'First text') && (int)$art['version'] === 3 && $r['version'] === 3, $art);
    $v2 = KnowledgeService::getVersion($conn, $ctx, $id, 2);
    ok('...and the text it replaced was kept first, as version 2 - nothing lost', str_contains($v2['body_html'], 'edited without'), $v2);
    $aud = $conn->query("SELECT action, detail FROM knowledge_audit WHERE object_type = 'article' AND object_id = $id AND action = 'version_restore'")->fetch(PDO::FETCH_ASSOC);
    ok('the restore is in the article\'s audit, with the version number', $aud && (json_decode((string)$aud['detail'], true)['version'] ?? null) === 1, $aud);
    $refused = '';
    try { KnowledgeService::restoreVersion($conn, $ctx, $id, 3); } catch (ServiceError $e) { $refused = $e->getMessage(); }
    ok('restoring the current version is refused', $refused !== '', $refused);
    $missing = '';
    try { KnowledgeService::getVersion($conn, $ctx, $id, 99); } catch (ServiceError $e) { $missing = $e->errorCode; }
    ok('a version that does not exist: not found', $missing === 'not_found', $missing);

    $setAuto('1');
    $save(['id' => $id, 'body_html' => '<p>Changed with the setting on.</p>']);
    $n1 = (int)$conn->query("SELECT version FROM knowledge_articles WHERE id = $id")->fetchColumn();
    ok('setting on: an ordinary save that changes the text keeps a version', $n1 === 4, $n1);
    $save(['id' => $id, 'next_review_date' => null]);
    $n2 = (int)$conn->query("SELECT version FROM knowledge_articles WHERE id = $id")->fetchColumn();
    ok('...but a save that changes neither title nor text does not', $n2 === 4, $n2);
} finally {
    if ($id) {
        $conn->exec("DELETE FROM knowledge_article_versions WHERE article_id = $id");
        $conn->exec("DELETE FROM knowledge_article_tags WHERE article_id = $id");
        $conn->exec("DELETE FROM knowledge_audit WHERE object_type = 'article' AND object_id = $id");
        $conn->exec("DELETE FROM knowledge_articles WHERE id = $id AND title LIKE 'ZZ465%'");
    }
    $setAuto($settingBefore === false ? null : $settingBefore);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
