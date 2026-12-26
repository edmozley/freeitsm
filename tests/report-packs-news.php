<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Report Packs: the News blocks (includes/report_packs/blocks_news.php) - the summary, reads over
 * time, the stories list and confirmations outstanding - counted the one way the file's header
 * says, over a fixed March 2001 so nothing real lands in the period; the pack's company (a story
 * for another company only is not in the Default company's pack, but is in "all companies"); and
 * the toolbox (every block in the News area, the area in the designer's AREAS list).
 *
 * Makes a second ZZ company FIRST (company scopes are cached for the run). NewsService::save()
 * opens its own transactions, so every row is a ZZ row, deleted in finally.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/report-packs-news.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ news stories (deleted after).\n");
}
$tag = 'ZZRN' . bin2hex(random_bytes(2));
$other = 0; $stories = []; $users = [];
try {
    $conn->prepare("INSERT INTO tenants (name, slug, is_default, is_active) VALUES (?, ?, 0, 1)")->execute(["$tag company", strtolower("$tag-co")]);
    $other = (int)$conn->lastInsertId();
    require_once __DIR__ . '/../includes/report_packs/design.php';
    require_once __DIR__ . '/../includes/services/news.php';
    if (!NewsService::ready($conn)) exit("Run Database Verification first (News tables).\n");
    $home = getDefaultTenantId($conn);
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $ctx = new ActorContext($admin, null, 'api');
    $range = ['preset' => 'custom', 'from_date' => '2001-03-01', 'to_date' => '2001-03-31', 'from_utc' => '2001-03-01 00:00:00', 'to_utc' => '2001-04-01 00:00:00', 'days' => 31, 'tz' => 'UTC'];
    $tile = fn(array $k, string $label) => (string)(array_values(array_filter($k['tiles'], fn($t) => $t['label'] === $label))[0]['value'] ?? '?');
    $before = rpNewsKpis($conn, $admin, [], $range, 'all');

    // Stories, put live on fixed March dates (published_datetime / publish_at set directly).
    $mk = function (string $title, array $in, ?string $wentLive) use ($conn, $ctx, &$stories): int {
        $id = NewsService::save($conn, $ctx, ['title' => $title, 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>x</p>']]]] + $in);
        $stories[] = $id;
        if ($wentLive) $conn->prepare("UPDATE news_stories SET status = 'published', published_datetime = ? WHERE id = ?")->execute([$wentLive, $id]);
        return $id;
    };
    $s1 = $mk("$tag Everyone in March", ['is_everyone' => true], '2001-03-05 09:00:00');
    $s2 = $mk("$tag Other company in March", ['is_everyone' => false, 'companies' => [$other]], '2001-03-12 09:00:00');
    $s3 = $mk("$tag Scheduled into March", ['is_everyone' => true], '2001-02-20 09:00:00');
    $conn->exec("UPDATE news_stories SET publish_at = '2001-03-20 08:00:00' WHERE id = $s3");   // pressed in Feb, went up in March
    $s4 = $mk("$tag February", ['is_everyone' => true], '2001-02-10 09:00:00');
    $mk("$tag Draft", ['is_everyone' => true], null);
    // A live story asking for confirmation, overdue (confirm_by in the past).
    $live = $mk("$tag Policy to confirm", ['is_everyone' => true, 'confirm_required' => true, 'confirm_by' => '2001-03-15'], gmdate('Y-m-d H:i:s', time() - 3600));

    // Reads: three on s1 in March (two confirmed), one on s2 in March, one on s4 in February.
    $mkUser = function (string $n, int $tenant) use ($conn, $tag, &$users): int {
        $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute([strtolower("$tag$n@example.invalid"), "$tag $n", $tenant]);
        return $users[] = (int)$conn->lastInsertId();
    };
    $u1 = $mkUser('a', $home); $u2 = $mkUser('b', $home); $u3 = $mkUser('c', $home); $u4 = $mkUser('d', $other);
    $read = $conn->prepare("INSERT INTO news_reads (story_id, user_id, read_datetime, confirmed_datetime) VALUES (?, ?, ?, ?)");
    $read->execute([$s1, $u1, '2001-03-05 10:00:00', '2001-03-05 10:01:00']);
    $read->execute([$s1, $u2, '2001-03-06 10:00:00', '2001-03-07 10:00:00']);
    $read->execute([$s1, $u3, '2001-03-20 10:00:00', null]);
    $read->execute([$s2, $u4, '2001-03-12 11:00:00', null]);
    $read->execute([$s4, $u1, '2001-02-11 10:00:00', null]);
    $read->execute([$live, $u1, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);

    echo "\nThe summary (all companies)\n";
    $k = rpNewsKpis($conn, $admin, [], $range, 'all');
    $d = fn(string $label) => (int)str_replace(',', '', $tile($k, $label)) - (int)str_replace(',', '', $tile($before, $label));
    ok('stories published in March: s1, s2 and the scheduled one (by when it went up) - not February\'s or the draft', $d('Stories published') === 3, $tile($k, 'Stories published'));
    ok('reads in March: 4 (February\'s is not counted)', $d('Reads') === 4, $tile($k, 'Reads'));
    ok('confirmations in March: 2', $d('Confirmations') === 2, $tile($k, 'Confirmations'));
    ok('live now counts the live story', $d('Live now') >= 1, $tile($k, 'Live now'));

    echo "\nThe pack's company\n";
    $list = rpNewsStories($conn, $admin, [], $range, (string)$home);
    $titles = array_column($list['rows'], 'story');
    ok("the Default company's pack has the stories for everyone, not the other company's", in_array("$tag Everyone in March", $titles, true)
        && in_array("$tag Scheduled into March", $titles, true) && !in_array("$tag Other company in March", $titles, true), implode(' | ', $titles));
    $all = array_column(rpNewsStories($conn, $admin, [], $range, 'all')['rows'], 'story');
    ok('...and "all companies" has it too', in_array("$tag Other company in March", $all, true), implode(' | ', $all));
    $ko = rpNewsStories($conn, $admin, [], $range, (string)$other);
    $ot = array_column($ko['rows'], 'story');
    ok("the other company's pack has its own story and the ones for everyone", in_array("$tag Other company in March", $ot, true) && in_array("$tag Everyone in March", $ot, true), implode(' | ', $ot));

    echo "\nThe stories list\n";
    $row = array_values(array_filter($list['rows'], fn($r) => $r['story'] === "$tag Everyone in March"))[0] ?? [];
    ok('a row: who it was for, when it went live, how many read it', ($row['for'] ?? '') === 'Everyone' && strpos((string)($row['reads'] ?? ''), '3') === 0 && ($row['confirmed'] ?? '') === '-', json_encode($row));
    ok('...the table has its columns', array_column($list['columns'], 'key') === ['story', 'topic', 'for', 'live', 'people', 'reads', 'confirmed']);

    echo "\nConfirmations outstanding\n";
    $c = rpNewsConfirmations($conn, $admin, [], $range, 'all');
    $cr = array_values(array_filter($c['rows'], fn($r) => $r['story'] === "$tag Policy to confirm"))[0] ?? [];
    $aud = NewsService::audienceSize($conn, $live);
    ok('the live policy is listed, with its confirmations and how many are still to confirm', $cr && $cr['confirmed'] === '1' && $cr['waiting'] === number_format(max(0, $aud - 1)), json_encode($cr));
    ok('...overdue, as its confirm-by date has passed', $aud <= 1 || ($cr['state'] ?? '') === 'Overdue', json_encode($cr));

    echo "\nReads over time\n";
    $tr = rpNewsTrend($conn, $admin, ['grouping' => 'month'], $range, 'all');
    ok('a chart with a reads and a confirmations series', $tr['kind'] === 'chart' && count($tr['series']) === 2);

    echo "\nThe toolbox\n";
    $items = rpToolboxItems();
    foreach (['news_kpis', 'news_trend', 'news_stories', 'news_confirmations'] as $key) {
        $title = t("reporting.packs.tool.$key.title");
        ok("$key is in the toolbox under News, with a title", ($items[$key]['area'] ?? '') === 'news' && strpos($title, 'reporting.') !== 0, $title);
    }
    preg_match('/const AREAS = (\[.*?\]);/s', (string)file_get_contents(__DIR__ . '/../assets/js/report-packs/designer.js'), $am);
    preg_match_all("/\['([a-z_]+)',/", $am[1] ?? '', $an);
    ok("the News area is in the designer's AREAS list (else its blocks never show)", in_array('news', $an[1], true));
} finally {
    $in = implode(',', array_map('intval', $stories ?: [0]));
    $conn->exec("DELETE FROM news_stories WHERE id IN ($in)");
    $conn->exec("DELETE FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"));
    if ($users) $conn->exec('DELETE FROM users WHERE id IN (' . implode(',', $users) . ')');
    if ($other) $conn->exec("DELETE FROM tenants WHERE id = $other");
    ok('nothing left behind', !(int)$conn->query("SELECT COUNT(*) FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn());
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
