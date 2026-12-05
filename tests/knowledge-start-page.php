<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Knowledge start page and pinned articles (GH #480).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/knowledge-start-page.php
 *
 * Through the real api/knowledge/knowledge_start.php and knowledge_pin.php as two
 * signed-in analysts, over ZZ480 articles made and removed here:
 *   - My articles: only mine, an overdue review first;
 *   - My drafts: unpublished articles I wrote;
 *   - Most read: counted from knowledge_audit 'view' rows in the last 30 days, most first,
 *     an older read not counted;
 *   - an archived article appears nowhere;
 *   - a pin is the analyst's own: mine shows, another analyst's does not;
 *   - pinning an article that does not exist is refused; unpinning works.
 *
 * @wiki Knowledge-Reading-and-Lists-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nKnowledge: the start page and pins (GH #480)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes articles and pins (and removes them).\n");
}
try { $conn->query("SELECT 1 FROM knowledge_pins LIMIT 0"); }
catch (PDOException $e) { echo "  SKIP  run Database Verification first: no knowledge_pins\n"; exit(0); }

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$admins = $conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
if (count($admins) < 2) { echo "  SKIP  needs two active administrators\n"; exit(0); }
[$me, $other] = array_map('intval', $admins);
$sessions = [];
$as = function (int $analyst) use ($sessDir, &$sessions): string {
    $sid = 'zz480' . $analyst . bin2hex(random_bytes(4));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analyst . ';analyst_name|s:5:"zz480";is_admin|i:1;csrf_token|s:1:"x";');
    $sessions[] = $sid;
    return $sid;
};
$mine = $as($me); $theirs = $as($other);
$call = function (string $sid, string $path, ?array $post = null) use ($url): array {
    $ch = curl_init("$url/api/knowledge/$path");
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30];
    if ($post !== null) $opts += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: x', 'Origin: ' . parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST)]];
    curl_setopt_array($ch, $opts);
    $b = (string)curl_exec($ch);
    return json_decode($b, true) ?: ['raw' => substr($b, 0, 300)];
};
$ids = fn(array $list) => array_map(fn($a) => (int)$a['id'], array_values(array_filter($list, fn($a) => str_starts_with($a['title'], 'ZZ480'))));

$made = [];
try {
    $mk = function (string $title, array $cols) use ($conn, &$made): int {
        $cols += ['body' => '<p>ZZ480</p>', 'is_published' => 1, 'is_archived' => 0];
        $keys = implode(', ', array_keys($cols));
        $conn->prepare("INSERT INTO knowledge_articles (title, $keys, created_datetime, modified_datetime) VALUES (?, " . implode(', ', array_fill(0, count($cols), '?')) . ", UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute(array_merge([$title], array_values($cols)));
        return $made[] = (int)$conn->lastInsertId();
    };
    $overdue = $mk('ZZ480 B overdue', ['author_id' => $other, 'owner_id' => $me, 'next_review_date' => gmdate('Y-m-d', strtotime('-3 days'))]);
    $plain   = $mk('ZZ480 A plain',   ['author_id' => $other, 'owner_id' => $me]);
    $draft   = $mk('ZZ480 Draft',     ['author_id' => $me, 'owner_id' => $other, 'is_published' => 0]);
    $archived = $mk('ZZ480 Archived', ['author_id' => $me, 'owner_id' => $me, 'is_archived' => 1]);
    $view = $conn->prepare("INSERT INTO knowledge_audit (object_type, object_id, action, analyst_id, created_datetime) VALUES ('article', ?, 'view', ?, ?)");
    foreach ([1, 2, 3] as $d) $view->execute([$plain, $me, gmdate('Y-m-d H:i:s', strtotime("-$d days"))]);
    $view->execute([$overdue, $me, gmdate('Y-m-d H:i:s', strtotime('-1 day'))]);
    $view->execute([$overdue, $me, gmdate('Y-m-d H:i:s', strtotime('-40 days'))]);   // too old
    $view->execute([$archived, $me, gmdate('Y-m-d H:i:s', strtotime('-1 day'))]);

    $s = $call($mine, 'knowledge_start.php');
    ok('the start page loads', !empty($s['success']), json_encode(array_slice($s, 0, 2)));
    ok('My articles: mine, the overdue review first', array_slice($ids($s['mine'] ?? []), 0, 2) === [$overdue, $plain], json_encode($ids($s['mine'] ?? [])));
    ok('My drafts: the unpublished one I wrote', $ids($s['drafts'] ?? []) === [$draft], json_encode($ids($s['drafts'] ?? [])));
    $mr = array_values(array_filter($s['most_read'] ?? [], fn($a) => str_starts_with($a['title'], 'ZZ480')));
    ok('Most read: 3 reads above 1, the 40-day-old read not counted', $ids($mr) === [$plain, $overdue] && (int)$mr[0]['read_count'] === 3 && (int)$mr[1]['read_count'] === 1, json_encode($mr));
    $everywhere = array_merge($ids($s['recent'] ?? []), $ids($s['mine'] ?? []), $ids($s['drafts'] ?? []), $ids($s['most_read'] ?? []), $ids($s['pinned'] ?? []));
    ok('the archived article appears nowhere', !in_array($archived, $everywhere, true));

    $p = $call($mine, 'knowledge_pin.php', ['article_id' => $plain, 'pinned' => true]);
    ok('I can pin an article', !empty($p['pinned']), json_encode($p));
    $call($theirs, 'knowledge_pin.php', ['article_id' => $overdue, 'pinned' => true]);
    $s = $call($mine, 'knowledge_start.php');
    ok('my pinned list has my pin, not the other analyst\'s', $ids($s['pinned'] ?? []) === [$plain], json_encode($ids($s['pinned'] ?? [])));
    ok('pinning an article that does not exist is refused', empty($call($mine, 'knowledge_pin.php', ['article_id' => 999999999, 'pinned' => true])['success']));
    $u = $call($mine, 'knowledge_pin.php', ['article_id' => $plain, 'pinned' => false]);
    ok('unpinning works', isset($u['pinned']) && $u['pinned'] === false && $ids($call($mine, 'knowledge_start.php')['pinned'] ?? []) === [], json_encode($u));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made as $id) {
        $conn->prepare("DELETE FROM knowledge_pins WHERE article_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM knowledge_audit WHERE object_type = 'article' AND object_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM knowledge_articles WHERE id = ?")->execute([$id]);
    }
    foreach ($sessions as $sid) @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZ480%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
