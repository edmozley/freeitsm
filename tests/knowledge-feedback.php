<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * "Was this helpful?" and "Report as outdated" on Knowledge articles (GH #468).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/knowledge-feedback.php
 *
 * Through the real endpoints - api/knowledge/article_feedback.php as two analysts and
 * api/self-service/knowledge_feedback.php as a signed-in portal user - over a ZZ468
 * article (published, audience customer, so the portal may read it) made and removed here:
 *   - a vote is one per reader; a second replaces the first;
 *   - a No with a comment appears in the analysts' feedback, and tells the owner;
 *   - the portal returns the reader's OWN vote only, never counts or comments;
 *   - signed out, the portal refuses;
 *   - Report as outdated needs a comment, makes the article due today, and the
 *     Review page's Feedback tab lists it;
 *   - only the owner (or a Knowledge manager) may resolve; resolved comments leave
 *     the Feedback tab.
 *
 * @wiki Knowledge-Feedback-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nKnowledge: Was this helpful? and Report as outdated (GH #468)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes an article and feedback (and removes them).\n");
}
try { $conn->query("SELECT 1 FROM knowledge_feedback LIMIT 0"); }
catch (PDOException $e) { echo "  SKIP  run Database Verification first: no knowledge_feedback\n"; exit(0); }

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$admins = $conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$portalUser = (int)$conn->query("SELECT id FROM users WHERE email IS NOT NULL ORDER BY id LIMIT 1")->fetchColumn();
if (count($admins) < 2 || !$portalUser) { echo "  SKIP  needs two active administrators and a portal user\n"; exit(0); }
[$owner, $other] = array_map('intval', $admins);
$sessions = [];
$sess = function (string $data) use ($sessDir, &$sessions): string {
    $sid = 'zz468' . bin2hex(random_bytes(6));
    file_put_contents("$sessDir/sess_$sid", $data);
    return $sessions[] = $sid;
};
$asOwner = $sess('analyst_id|i:' . $owner . ';analyst_name|s:5:"zz468";is_admin|i:1;csrf_token|s:1:"x";');
$asOther = $sess('analyst_id|i:' . $other . ';analyst_name|s:5:"zz468";is_admin|i:1;csrf_token|s:1:"x";');
$asPortal = $sess('ss_user_id|i:' . $portalUser . ';csrf_token|s:1:"x";');
$origin = parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST);
$call = function (?string $sid, string $path, ?array $post = null) use ($url, $origin): array {
    $ch = curl_init("$url/api/$path");
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30];
    if ($sid) $opts[CURLOPT_COOKIE] = "PHPSESSID=$sid";
    if ($post !== null) $opts += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: x', "Origin: $origin"]];
    curl_setopt_array($ch, $opts);
    $b = (string)curl_exec($ch);
    return json_decode($b, true) ?: ['raw' => substr($b, 0, 300)];
};

$articleId = 0;
try {
    $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, owner_id, is_published, audience, created_datetime, modified_datetime, next_review_date)
                    VALUES ('ZZ468 Map a network drive', '<p>Open Explorer.</p>', ?, ?, 1, 'customer', UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?)")
         ->execute([$owner, $owner, gmdate('Y-m-d', strtotime('+90 days'))]);
    $articleId = (int)$conn->lastInsertId();
    $A = 'knowledge/article_feedback.php';

    $call($asOther, $A, ['article_id' => $articleId, 'action' => 'vote', 'helpful' => true]);
    $r = $call($asOther, $A, ['article_id' => $articleId, 'action' => 'vote', 'helpful' => false, 'comment' => 'ZZ468 the share path is wrong']);
    ok('a second vote replaces the first: 0 yes, 1 no', ($r['yes'] ?? -1) === 0 && ($r['no'] ?? -1) === 1, json_encode(array_intersect_key($r, ['yes' => 1, 'no' => 1, 'error' => 1])));
    ok('the No with its comment is in the analysts\' feedback', in_array('ZZ468 the share path is wrong', array_column($r['comments'] ?? [], 'comment'), true));
    $told = (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $owner AND event_type = 'knowledge.feedback' AND entity_id = $articleId")->fetchColumn();
    ok('the owner is told in the bell', $told >= 1, (string)$told);

    $p = $call($asPortal, 'self-service/knowledge_feedback.php', ['article_id' => $articleId, 'helpful' => true]);
    ok('a portal reader can vote', !empty($p['success']) && !empty($p['mine']['helpful']), json_encode($p));
    ok('the portal returns only the reader\'s own vote - no counts, no comments', !isset($p['yes']) && !isset($p['comments']));
    ok('signed out, the portal refuses', empty($call(null, 'self-service/knowledge_feedback.php', ['article_id' => $articleId, 'helpful' => true])['success']));

    ok('Report as outdated needs a comment', empty($call($asOther, $A, ['article_id' => $articleId, 'action' => 'outdated', 'comment' => ' '])['success']));
    $call($asOther, $A, ['article_id' => $articleId, 'action' => 'outdated', 'comment' => 'ZZ468 the old server is gone']);
    $due = $conn->query("SELECT next_review_date FROM knowledge_articles WHERE id = $articleId")->fetchColumn();
    ok('reporting makes the article due for review today', $due === gmdate('Y-m-d'), (string)$due);
    $rv = $call($asOwner, 'knowledge/get_review_list.php?filter=feedback');
    ok('the Review page Feedback tab lists it', in_array($articleId, array_map('intval', array_column($rv['articles'] ?? [], 'id')), true), json_encode(array_slice($rv, 0, 2)));

    $r = $call($asOwner, $A . '?article_id=' . $articleId);
    $ids = array_column($r['comments'] ?? [], 'id');
    ok('the owner can resolve', !empty($r['can_resolve']));
    $nr = $conn->query("SELECT 1 FROM analysts WHERE id = $other")->fetchColumn();
    foreach ($ids as $fid) $call($asOwner, $A, ['article_id' => $articleId, 'action' => 'resolve', 'feedback_id' => (int)$fid, 'resolved' => true]);
    $r = $call($asOwner, $A . '?article_id=' . $articleId);
    ok('resolved comments are no longer open', ($r['open'] ?? -1) === 0, json_encode($r['open'] ?? null));
    $rv = $call($asOwner, 'knowledge/get_review_list.php?filter=feedback');
    ok('...and leave the Feedback tab', !in_array($articleId, array_map('intval', array_column($rv['articles'] ?? [], 'id')), true));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($articleId) {
        $conn->prepare("DELETE FROM knowledge_feedback WHERE article_id = ?")->execute([$articleId]);
        $conn->prepare("DELETE FROM notifications WHERE entity_type = 'knowledge_article' AND entity_id = ?")->execute([$articleId]);
        $conn->prepare("DELETE FROM knowledge_articles WHERE id = ?")->execute([$articleId]);
    }
    foreach ($sessions as $sid) @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZ468%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
