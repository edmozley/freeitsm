<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Real database regression for deleting folders that hold only recycled articles.
 * Run with FREEITSM_TEST_DATABASE=<configured database> php tests/knowledge-folder-recycle-bin.php.
 * Only ZZ fixtures are written, inside one transaction always rolled back. No
 * article archive/save workflows, emails, settings changes or real data cleanup.
 */
$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/services/knowledge.php';
$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
// Invoke the shipped UI adapters without running their session/HTTP bootstrap.
$source = file_get_contents($root . '/api/knowledge/folders.php');
foreach (['handleDelete', 'handleList', 'requireFolderAccess', 'knowledgeAudit'] as $name) {
    if (!preg_match('/^function ' . $name . '\([^\n]*\).*?^\}/ms', $source, $match)) throw new RuntimeException($name);
    eval($match[0]);
}
$pass = 0; $fail = 0;
$check = function ($label, $ok) use (&$pass, &$fail) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    $ok ? $pass++ : $fail++;
};
$refused = function ($label, callable $call) use ($check) {
    try { $call(); $check($label, false); } catch (ServiceError $e) { $check($label, true); }
};
$conn->beginTransaction();
try {
    $tag = 'zzfolderbin' . bin2hex(random_bytes(5));
    $people = [];
    foreach (['allowed', 'denied', 'noaccess'] as $who) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
            ->execute([$tag . $who, 'ZZ ' . $who, $tag . $who . '@example.invalid']);
        $people[] = (int)$conn->lastInsertId();
    }
    [$actor, $denied, $noaccess] = $people;
    $conn->prepare('UPDATE analysts SET can_access_all_modules = 0 WHERE id = ?')->execute([$noaccess]);
    $_SESSION = ['analyst_id' => $actor];
    $ctx = new ActorContext($actor, null, 'ui');
    $folder = function ($parent = null, $restricted = 0, $inherit = 1) use ($conn, $tag) {
        $conn->prepare('INSERT INTO knowledge_folders (parent_id, name, is_restricted, inherit_permissions) VALUES (?, ?, ?, ?)')->execute([$parent, 'ZZ ' . $tag, $restricted, $inherit]);
        knowledgeAclResetCaches();
        return (int)$conn->lastInsertId();
    };
    $article = function ($folder, $archived = 1, $published = 1) use ($conn, $actor, $tag) {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, folder_id, is_archived, is_published, audience) VALUES (?, '<p>ZZ retained body</p>', ?, ?, ?, ?, 'internal')")
            ->execute(['ZZ ' . $tag, $actor, $folder, $archived, $published]);
        return (int)$conn->lastInsertId();
    };
    $delete = function ($id) use ($conn, $actor) {
        ob_start();
        try { handleDelete($conn, $actor, ['id' => $id]); return json_decode(ob_get_contents(), true); }
        finally { ob_end_clean(); }
    };
    $listed = function () use ($conn, $actor) {
        ob_start();
        try { handleList($conn, $actor); return array_column(json_decode(ob_get_contents(), true)['folders'], 'id'); }
        finally { ob_end_clean(); }
    };
    $row = function ($table, $id) use ($conn) {
        $st = $conn->prepare('SELECT * FROM ' . $table . ' WHERE id = ?'); $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC);
    };
    $read = function ($who, $id, $mode = null) use ($conn) {
        knowledgeAclResetCaches();
        if ($mode !== null) KnowledgeAclCache::set('mode', $mode);
        return knowledgeCanRead($conn, KnowledgeViewer::forAnalyst($conn, $who), $id, ['lifecycle' => 'any']);
    };
    $parent = $folder(null, 1, 0);
    $conn->prepare("INSERT INTO knowledge_acl (object_type, object_id, principal_type, principal_id) VALUES ('folder', ?, 'analyst', ?)")->execute([$parent, $actor]);
    $child = $folder($parent);
    $legacy = $row('knowledge_folders', $child);
    unset($legacy['is_deleted']);
    $legacy['access'] = KnowledgeTransferService::access($conn, 'folder', $child);
    $key = hash_hmac('sha256', 'freeitsm/knowledge-revision/v1', getEncryptionKey(), true);
    $check('the new status column preserves existing folder revision tokens',
        KnowledgeTransferService::revision($conn, 'folder', $child) === hash_hmac('sha256', json_encode($legacy, JSON_THROW_ON_ERROR), $key));
    $id = $article($child);
    $other = $article($child);
    $check('positive/negative permission controls before deletion', $read($actor, $id) && !$read($denied, $id));
    $result = $delete($child);
    $check('an archived-only folder can be deleted through the UI adapter', $result['success'] ?? false);
    if (!($result['success'] ?? false)) throw new RuntimeException('Control: recycled articles still block folder deletion.');
    $check('deleted folder disappears from the normal list', !in_array($child, $listed(), true));
    $check('article body, archived state and original folder survive',
        $row('knowledge_articles', $id)['body'] === '<p>ZZ retained body</p>'
        && (int)$row('knowledge_articles', $id)['is_archived'] === 1
        && (int)$row('knowledge_articles', $id)['folder_id'] === $child);
    $check('retained permissions admit the original reader and deny the other', $read($actor, $id) && !$read($denied, $id));
    $refused('deleted folder is not a REST read/write target', function () use ($conn, $ctx, $child) { KnowledgeTransferService::object($conn, $ctx, 'folder', $child); });
    $refused('creating a child in a deleted folder is refused', function () use ($conn, $ctx, $child) { KnowledgeTransferService::createFolder($conn, $ctx, ['name' => 'ZZ stale', 'parent_id' => $child]); });
    $refused('saving an article into a deleted folder is refused', function () use ($conn, $ctx, $child) { KnowledgeService::saveArticle($conn, $ctx, ['title' => 'ZZ stale', 'folder_id' => $child, 'processing' => 'suppress']); });
    $check('a parent containing only deleted children can be deleted', $delete($parent)['success'] ?? false);
    $check('deleted ancestor still protects the archived article', $read($actor, $id) && !$read($denied, $id));
    $refused('a denied reader cannot restore the article or its folders', function () use ($conn, $denied, $id) { KnowledgeService::restoreArticle($conn, new ActorContext($denied, null, 'ui'), $id); });
    $check('denied restore leaves both folders deleted', (int)$row('knowledge_folders', $parent)['is_deleted'] === 1 && (int)$row('knowledge_folders', $child)['is_deleted'] === 1);
    $replacement = $folder();
    KnowledgeService::restoreArticle($conn, $ctx, $id);
    $check('restore reactivates the original folder and its ancestors', (int)$row('knowledge_folders', $parent)['is_deleted'] === 0 && (int)$row('knowledge_folders', $child)['is_deleted'] === 0);
    $check('restored article keeps original identity and permissions', (int)$row('knowledge_articles', $id)['folder_id'] === $child && $read($actor, $id) && !$read($denied, $id));
    $check('other recycled article stays recycled; same-name replacement stays separate', (int)$row('knowledge_articles', $other)['is_archived'] === 1 && $replacement !== $parent && $row('knowledge_folders', $replacement));
    $refused('restoring an already live article is refused', function () use ($conn, $ctx, $id) { KnowledgeService::restoreArticle($conn, $ctx, $id); });
    $refused('live articles still prevent deleting their folder', function () use ($conn, $ctx, $child) { KnowledgeTransferService::deleteFolder($conn, $ctx, $child); });
    $refused('active subfolders still prevent deleting their parent', function () use ($conn, $ctx, $parent) { KnowledgeTransferService::deleteFolder($conn, $ctx, $parent); });
    $draftFolder = $folder();
    $article($draftFolder, null, 0);
    $refused('an unpublished article with NULL archive flag blocks deletion', function () use ($conn, $ctx, $draftFolder) { KnowledgeTransferService::deleteFolder($conn, $ctx, $draftFolder); });
    $empty = $folder();
    $refused('analysts without Knowledge access cannot delete folders', function () use ($conn, $noaccess, $empty) { KnowledgeTransferService::deleteFolder($conn, new ActorContext($noaccess, null, 'ui'), $empty); });
    $refused('an unreadable folder cannot be deleted by ID', function () use ($conn, $denied, $parent) { KnowledgeTransferService::deleteFolder($conn, new ActorContext($denied, null, 'ui'), $parent); });
    $hidden = $article($empty, 0);
    $conn->prepare('UPDATE knowledge_articles SET inherit_permissions = 0, is_restricted = 1 WHERE id = ?')->execute([$hidden]);
    $check('hidden-article fixture is unreadable to the deleter', !$read($actor, $hidden));
    $refused('even unreadable active articles block folder deletion', function () use ($conn, $ctx, $empty) { KnowledgeTransferService::deleteFolder($conn, $ctx, $empty); });
    foreach (['containers', 'filing'] as $mode) {
        $leaf = $folder($parent, 0, 0);
        $a = $article($leaf);
        $conn->prepare("INSERT INTO knowledge_acl (object_type, object_id, principal_type, principal_id) VALUES ('folder', ?, 'analyst', ?)")->execute([$leaf, $denied]);
        $conn->prepare('UPDATE knowledge_articles SET inherit_permissions = 0 WHERE id = ?')->execute([$a]);
        $before = [$read($actor, $a, $mode), $read($denied, $a, $mode)];
        KnowledgeTransferService::deleteFolder($conn, $ctx, $leaf);
        $check($mode . ': own article rules and ancestor rules survive deletion', $before === [$read($actor, $a, $mode), $read($denied, $a, $mode)]);
        KnowledgeService::restoreArticle($conn, $ctx, $a);
        $check($mode . ': the same rules survive restoration', $before === [$read($actor, $a, $mode), $read($denied, $a, $mode)]);
    }
} catch (Throwable $e) {
    $check($e->getMessage(), false);
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    knowledgeAclResetCaches();
}
if (isset($child, $id)) $check('fixture folder and article writes were rolled back', !$row('knowledge_folders', $child) && !$row('knowledge_articles', $id));
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
