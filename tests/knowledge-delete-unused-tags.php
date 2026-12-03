<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #463: Delete unused tags, through the real endpoint (api/knowledge/knowledge_tags.php).
 *
 *   FREEITSM_TEST_DATABASE=<db> FREEITSM_TEST_URL=http://localhost/<install> FREEITSM_SESS_DIR=<session dir>
 *   php tests/knowledge-delete-unused-tags.php
 *
 * Over HTTP, so the fixtures are committed: ZZ tags, a ZZ archived article and two ZZ analysts,
 * all deleted again in finally. The test only ever asks the server to delete ITS OWN tag ids, so
 * no other tag on the install is touched.
 *
 * Checks: a tag no article uses is listed and deleted; a tag used only by an ARCHIVED article
 * (count 0 in the sidebar) is neither listed nor deleted; a tag in use is kept even when its id
 * is sent; an analyst without the Knowledge administrator floor is refused; GET never deletes.
 */
$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/includes/functions.php';
$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '') { echo "Set FREEITSM_TEST_URL to this install's address.\n"; exit(1); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ini_get('session.save_path') ?: sys_get_temp_dir()), '/\\');

$pass = 0; $fail = 0;
$check = function (string $label, bool $ok, $detail = '') use (&$pass, &$fail) {
    echo ($ok ? '  PASS ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : '  ' . json_encode($detail)) . "\n";
    $ok ? $pass++ : $fail++;
};

$tag = 'zztag' . bin2hex(random_bytes(4));
$made = ['tags' => [], 'articles' => [], 'analysts' => [], 'sessions' => []];
try {
    $analyst = function (string $who, int $admin) use ($conn, $tag, &$made) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, ?, 1, 1)")
             ->execute([$tag . $who, 'ZZ ' . $who, $tag . $who . '@example.invalid', $admin]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $admin = $analyst('admin', 1);
    $plain = $analyst('plain', 0);
    $newTag = function (string $name) use ($conn, $tag, &$made) {
        $conn->prepare('INSERT INTO knowledge_tags (name) VALUES (?)')->execute([$tag . ' ' . $name]);
        return $made['tags'][] = (int)$conn->lastInsertId();
    };
    $unused   = $newTag('unused');
    $archived = $newTag('archived only');
    $inUse    = $newTag('in use');
    $article = function (int $archivedFlag, array $tagIds) use ($conn, $tag, $admin, &$made) {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_archived, is_published) VALUES (?, '<p>ZZ</p>', ?, ?, 1)")
             ->execute(['ZZ ' . $tag, $admin, $archivedFlag]);
        $id = $made['articles'][] = (int)$conn->lastInsertId();
        foreach ($tagIds as $t) $conn->prepare('INSERT INTO knowledge_article_tags (article_id, tag_id) VALUES (?, ?)')->execute([$id, $t]);
    };
    $article(1, [$archived]);
    $article(0, [$inUse]);

    $session = function (int $id, int $isAdmin) use ($sessDir, &$made) {
        $sid = 'zztag' . bin2hex(random_bytes(8));
        $csrf = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $id . ';analyst_name|s:4:"zztg";is_admin|i:' . $isAdmin . ';csrf_token|s:64:"' . $csrf . '";');
        $made['sessions'][] = "$sessDir/sess_$sid";
        return [$sid, $csrf];
    };
    $call = function (array $s, string $method, string $query = '', ?array $body = null) use ($base) {
        $ch = curl_init("$base/api/knowledge/knowledge_tags.php" . $query);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => 'PHPSESSID=' . $s[0],
                 CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $s[1]]];
        if ($method === 'POST') { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = json_encode($body ?? []); }
        curl_setopt_array($ch, $opts);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };
    $exists = function (int $id) use ($conn) {
        $st = $conn->prepare('SELECT 1 FROM knowledge_tags WHERE id = ?'); $st->execute([$id]); return (bool)$st->fetchColumn();
    };
    $adminS = $session($admin, 1);
    $plainS = $session($plain, 0);

    // The sidebar list: the archived-only tag shows a 0 count, like the unused one.
    $list = $call($adminS, 'GET');
    $count = [];
    foreach ($list['tags'] ?? [] as $t) $count[(int)$t['id']] = (int)$t['article_count'];
    $check('CONTROL: the sidebar counts 0 for both the unused and the archived-only tag', ($count[$unused] ?? -1) === 0 && ($count[$archived] ?? -1) === 0, $count[$unused] ?? null);

    $u = $call($adminS, 'GET', '?action=unused');
    $ids = array_map(fn($t) => (int)$t['id'], $u['tags'] ?? []);
    $check('unused: lists the tag no article uses', in_array($unused, $ids, true), $u);
    $check('...but not the one only an archived article uses', !in_array($archived, $ids, true));
    $check('...nor the one in use', !in_array($inUse, $ids, true));
    $check('GET never deletes', $exists($unused));

    $r = $call($plainS, 'GET', '?action=unused');
    $check('an analyst without the Knowledge administrator floor is refused the list', empty($r['success']), $r);
    $r = $call($plainS, 'POST', '', ['action' => 'delete_unused', 'ids' => [$unused]]);
    $check('...and the delete', empty($r['success']) && $exists($unused), $r);

    $r = $call($adminS, 'POST', '', ['action' => 'delete_unused', 'ids' => [$unused, $archived, $inUse]]);
    $check('delete: the unused tag goes', !empty($r['success']) && !$exists($unused), $r);
    $check('...the archived-only and in-use tags stay, though their ids were sent', $exists($archived) && $exists($inUse));
    $check('...and the answer says one deleted, two kept', ($r['deleted'] ?? null) === 1 && ($r['kept'] ?? null) === 2, $r);
    $st = $conn->prepare('SELECT COUNT(*) FROM knowledge_article_tags WHERE tag_id IN (?, ?)'); $st->execute([$archived, $inUse]);
    $check('no article loses a tag', (int)$st->fetchColumn() === 2);
} catch (Throwable $e) {
    $check('no unexpected exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    if ($made['articles']) {
        $in = implode(',', $made['articles']);
        $conn->exec("DELETE FROM knowledge_article_tags WHERE article_id IN ($in)");
        $conn->exec("DELETE FROM knowledge_articles WHERE id IN ($in)");
    }
    if ($made['tags']) $conn->exec('DELETE FROM knowledge_tags WHERE id IN (' . implode(',', $made['tags']) . ')');
    if ($made['analysts']) $conn->exec('DELETE FROM analysts WHERE id IN (' . implode(',', $made['analysts']) . ')');
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
