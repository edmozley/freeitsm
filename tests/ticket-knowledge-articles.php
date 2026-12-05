<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Knowledge articles in replies and on tickets (GH #467).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/ticket-knowledge-articles.php
 *
 * Over two ZZ467 articles (one customers can read, one internal) and a ZZ467
 * ticket, all removed at the end, as a signed-in administrator:
 *   - the article links found in a body: the portal's and the analyst's addresses,
 *     an &amp; in an href, and not a ticket or task link that happens to say ?id=;
 *   - a reply's picker lists only what the requester can read, with the full portal
 *     address; the analyst's lists both, with the Knowledge link;
 *   - a saved note that links an article records it, once, as "note";
 *   - Link to... records one by hand, a second time adds nothing, unlink removes it;
 *   - the article says how many tickets used it and lists them.
 *
 * @wiki Knowledge-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/knowledge/ticket_articles.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nKnowledge articles on tickets (GH #467)\n" . str_repeat('=', 72) . "\n";
// Part 1 needs no database.
$ids = ticketArticleIdsInHtml('<p>See <a href="https://help.example.com/self-service/help-centre.php?id=12">this</a> and '
    . '<a href="/knowledge/?article=7">that</a>, <a href="knowledge/index.php?x=1&amp;article=9">the other</a>, '
    . 'again help-centre.php?id=12, and not <a href="/tickets/?ticket_id=55">a ticket</a> or tasks/?id=3.</p>');
ok('links found: portal, analyst, &amp; in an href; repeats once; ticket and task links ignored', $ids === [12, 7, 9], json_encode($ids));

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes articles, a ticket and a note (and removes them).\n");
}
if (!ticketArticlesReady($conn)) { echo "  SKIP  run Database Verification first: no ticket_knowledge_articles\n"; exit(0); }
$admin  = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tenant = getActiveTenantId($conn, $admin);
$status = (int)$conn->query("SELECT id FROM ticket_statuses ORDER BY id LIMIT 1")->fetchColumn();

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zz467' . bin2hex(random_bytes(6));
$csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zz467";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (string $path, ?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};

$pub = $int = $ticket = 0;
try {
    $mkArticle = function (string $title, string $audience) use ($conn, $admin, $tenant): int {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, is_archived, tenant_id, audience, created_datetime, modified_datetime)
                        VALUES (?, '<p>ZZ</p>', ?, 1, 0, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$title, $admin, $tenant, $audience]);
        return (int)$conn->lastInsertId();
    };
    $pub = $mkArticle('ZZ467 Reset your password', 'customer');
    $int = $mkArticle('ZZ467 Server room door code', 'internal');
    $conn->prepare("INSERT INTO tickets (tenant_id, ticket_number, subject, status_id, created_datetime, updated_datetime)
                    VALUES (?, ?, 'ZZ467 cannot log in', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$tenant ?: null, 'ZZ467-' . bin2hex(random_bytes(3)), $status ?: null]);
    $ticket = (int)$conn->lastInsertId();

    $r = $http("tickets/ticket_articles.php?pick=1&for=requester&ticket_id=$ticket&q=ZZ467");
    $titles = array_column($r['articles'] ?? [], 'title');
    ok('a reply offers only what the requester can read', $titles === ['ZZ467 Reset your password'], json_encode($r));
    $u = (string)($r['articles'][0]['url'] ?? '');
    ok('...with the full portal address', preg_match('~^https?://~', $u) && str_ends_with($u, "self-service/help-centre.php?id=$pub"), $u);
    $r = $http("tickets/ticket_articles.php?pick=1&for=analyst&ticket_id=$ticket&q=ZZ467");
    ok('an internal note offers both, with the Knowledge link', count($r['articles'] ?? []) === 2
        && str_ends_with((string)$r['articles'][1]['url'], "knowledge/?article=$int"), json_encode($r));

    $n = $http('tickets/save_note.php', ['ticket_id' => $ticket, 'note_text' => "Gave them ZZ467 - {$url}/knowledge/?article=$int", 'is_internal' => true]);
    $rows = $conn->query("SELECT article_id, source FROM ticket_knowledge_articles WHERE ticket_id = $ticket")->fetchAll(PDO::FETCH_ASSOC);
    ok('a saved note that links an article records it as "note"', !empty($n['success']) && count($rows) === 1 && (int)$rows[0]['article_id'] === $int && $rows[0]['source'] === 'note', json_encode([$n, $rows]));

    // A sent reply records through the same two calls send_email.php makes after sending.
    ticketArticlesRecord($conn, $ticket, ticketArticleIdsInHtml('<a href="' . $u . '">Reset your password</a>'), 'reply', $admin);
    $src = $conn->query("SELECT source FROM ticket_knowledge_articles WHERE ticket_id = $ticket AND article_id = $pub")->fetchColumn();
    ok('a reply\'s portal link records the article as "reply"', $src === 'reply', (string)$src);

    $r = $http('tickets/ticket_articles.php', ['ticket_id' => $ticket, 'article_id' => $pub, 'action' => 'link']);
    $cnt = (int)$conn->query("SELECT COUNT(*) FROM ticket_knowledge_articles WHERE ticket_id = $ticket")->fetchColumn();
    ok('linking by hand an article already there adds nothing', !empty($r['success']) && $cnt === 2 && count($r['articles'] ?? []) === 2, json_encode($r));
    $r = $http("tickets/ticket_articles.php?ticket_id=$ticket");
    ok('the ticket lists both, with their titles', array_column($r['articles'] ?? [], 'title') === ['ZZ467 Server room door code', 'ZZ467 Reset your password'], json_encode($r));

    $r = $http("knowledge/article_tickets.php?id=$pub");
    ok('the article says it was used in 1 ticket, and lists it', ($r['total'] ?? 0) === 1 && (int)($r['tickets'][0]['id'] ?? 0) === $ticket, json_encode($r));

    $r = $http('tickets/ticket_articles.php', ['ticket_id' => $ticket, 'article_id' => $pub, 'action' => 'unlink']);
    ok('unlink takes it off the ticket', !empty($r['success']) && array_column($r['articles'] ?? [], 'id') === [$int], json_encode($r));
    $r = $http("knowledge/article_tickets.php?id=$pub");
    ok('...and the article\'s count goes back to none', ($r['total'] ?? -1) === 0, json_encode($r));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($ticket) {
        $conn->exec("DELETE FROM ticket_knowledge_articles WHERE ticket_id = $ticket");
        try { $conn->exec("DELETE FROM ticket_notes WHERE ticket_id = $ticket"); } catch (Throwable $e) {}
        try { $conn->exec("DELETE FROM ticket_audit WHERE ticket_id = $ticket"); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM tickets WHERE id = $ticket");
    }
    foreach ([$pub, $int] as $a) if ($a) $conn->exec("DELETE FROM knowledge_articles WHERE id = $a");
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZ467%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE 'ZZ467%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
