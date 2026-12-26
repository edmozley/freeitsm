<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * The News demo pack (database/demo-data/news.json, System -> Demo data): import it, check what
 * it made (eight stories in their states, blocks, an event dated from the import, reads and
 * confirmations, one story for one company, topics merged with the install's own by name), then
 * remove it and check that everything it made - and a picture someone added to a demo story,
 * file and all - went, and that a real story and the install's own topics were left alone.
 *
 * Needs the Core demo imported. Puts the pack back the way it was found (imported or not).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/demo-news.php
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
$pass = 0; $fail = 0;
function ok(string $what, bool $good, string $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . $detail : '') . "\n"; }
}
require_once 'includes/demo_import.php';
require_once 'includes/services/news.php';
require_once 'includes/file_stores.php';
if (!NewsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
if (!(int)$conn->query("SELECT COUNT(*) FROM users WHERE is_demo = 1 AND email = 'alice.johnson@example.com'")->fetchColumn()) {
    echo "SKIPPED: import the Core demo first.\n"; exit(0);
}
$q = fn(string $sql) => $conn->query($sql)->fetchColumn();
$wasIn = demoRowCount($conn, 'news') > 0;
$tag = 'ZZDN' . bin2hex(random_bytes(2));
$real = 0; $realTopic = 0;
try {
    $admin = (int)$q("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1");
    $ctx = new ActorContext($admin, null, 'api');
    // A real story and a real topic, which the demo must never touch.
    $realTopic = NewsService::saveTopic($conn, $ctx, ['name' => "$tag Topic", 'colour' => '#336699']);
    $real = NewsService::save($conn, $ctx, ['title' => "$tag Real story", 'topic_id' => $realTopic, 'is_everyone' => true, 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>real</p>']]]]);
    $topicsBefore = (int)$q("SELECT COUNT(*) FROM news_topics WHERE is_demo = 0");

    echo "\nImport\n";
    $r = demoImportModule($conn, 'news');
    ok('the pack imports', ($r['inserted'] ?? $r['imported'] ?? 1) > 0, json_encode($r));
    $st = $conn->query("SELECT title, status, is_everyone, is_pinned, confirm_required, publish_at, expire_at FROM news_stories WHERE is_demo = 1")->fetchAll(PDO::FETCH_ASSOC);
    $states = array_count_values(array_map(fn($s) => NewsService::state($s + ['publish_at' => $s['publish_at'], 'expire_at' => $s['expire_at']]), $st));
    ok('eight stories: six live, one scheduled, one draft', count($st) === 8 && ($states['live'] ?? 0) === 6 && ($states['scheduled'] ?? 0) === 1 && ($states['draft'] ?? 0) === 1, json_encode($states));
    ok('...one pinned, one asking for confirmation, one for one company only', array_sum(array_column($st, 'is_pinned')) === 1
        && array_sum(array_column($st, 'confirm_required')) === 1 && count(array_filter($st, fn($s) => !$s['is_everyone'])) === 1
        && (int)$q("SELECT COUNT(*) FROM news_audiences a JOIN news_stories s ON s.id = a.story_id WHERE s.is_demo = 1 AND a.audience_type = 'company'") === 1);
    $blocks = $conn->query("SELECT b.block_type, b.content FROM news_blocks b JOIN news_stories s ON s.id = b.story_id WHERE s.is_demo = 1")->fetchAll(PDO::FETCH_ASSOC);
    $clean = true;
    foreach ($blocks as $b) { $c = json_decode($b['content'], true); if (NewsService::cleanBlock(['type' => $b['block_type'], 'content' => $c])['content'] != $c) { $clean = false; break; } }
    ok('every block is one the editor would save as it is (cleanBlock changes nothing)', $clean && count($blocks) > 40, (string)count($blocks));
    $ev = array_values(array_filter($blocks, fn($b) => $b['block_type'] === 'event'));
    $dates = array_map(fn($b) => json_decode($b['content'], true)['date'] ?? '', $ev);
    ok('an event block is dated from the day of the import, never a token', $ev && !array_filter($dates, fn($d) => !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))
        && min($dates) >= gmdate('Y-m-d'), json_encode($dates));
    ok('no fixed calendar dates in the words', !preg_match('/\b(January|February|March)\b/', implode(' ', array_column($blocks, 'content')) . implode(' ', array_column($st, 'title'))));
    // The photos: stored as pictures of their own stories, the files on disk, every block pointing
    // at a picture of ITS story, and each story that shows one crediting it.
    $imgs = $conn->query("SELECT i.id, i.story_id, i.stored_name, i.is_demo FROM news_images i JOIN news_stories s ON s.id = i.story_id WHERE s.is_demo = 1")->fetchAll(PDO::FETCH_ASSOC);
    $files = array_filter($imgs, fn($i) => is_file(fileStorePath('news-images', $i['story_id'] . '/' . $i['stored_name'])));
    ok('the 14 photos are stored as pictures of their stories, files and all, stamped demo', count($imgs) === 14 && count($files) === 14 && !array_filter($imgs, fn($i) => !(int)$i['is_demo']), count($imgs) . '/' . count($files));
    $wrong = 0; $credited = true;
    foreach ($conn->query("SELECT id FROM news_stories WHERE is_demo = 1")->fetchAll(PDO::FETCH_COLUMN) as $sid) {
        $bl = NewsService::blocks($conn, (int)$sid);
        $ids = NewsService::imageIds($bl);
        foreach ($ids as $iid) if ((int)$q("SELECT story_id FROM news_images WHERE id = " . (int)$iid) !== (int)$sid) $wrong++;
        $text = implode(' ', array_map(fn($b) => $b['content']['html'] ?? '', $bl));
        if ($ids && (strpos($text, 'on <a href="https://unsplash.com"') === false || !preg_match('/Photos? by <a href="https:\/\/unsplash\.com\/photos\//', $text))) $credited = false;
    }
    ok('every picture in a block belongs to that story (as the editor insists)', $wrong === 0, (string)$wrong);
    ok('...and every story with a photo credits it: "Photo by <name> on Unsplash", linked', $credited);
    ok('the photos ship with their credits and the licence', is_file('database/demo-data/news/CREDITS.md')
        && substr_count((string)file_get_contents('database/demo-data/news/CREDITS.md'), 'https://unsplash.com/photos/') === 14
        && strpos((string)file_get_contents('database/demo-data/news/CREDITS.md'), 'https://unsplash.com/license') !== false);
    $pol = (int)$q("SELECT id FROM news_stories WHERE is_demo = 1 AND confirm_required = 1");
    ok('the policy: eight confirmed, more still to confirm', (int)$q("SELECT COUNT(*) FROM news_reads WHERE story_id = $pol AND confirmed_datetime IS NOT NULL") === 8
        && NewsService::audienceSize($conn, $pol) > 8);
    ok("topics: the install's own are used by name - one of each name, none taken over", (int)$q("SELECT COUNT(*) FROM (SELECT name FROM news_topics GROUP BY name HAVING COUNT(*) > 1) d") === 0
        && (int)$q("SELECT COUNT(*) FROM news_topics WHERE is_demo = 0") === $topicsBefore);

    echo "\nRemove\n";
    // Someone adds a picture to a demo story before the demo is removed.
    $s1 = (int)$q("SELECT id FROM news_stories WHERE is_demo = 1 ORDER BY id LIMIT 1");
    $dir = fileStorePath('news-images', (string)$s1);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    file_put_contents("$dir/$tag.png", 'x');
    $conn->prepare("INSERT INTO news_images (story_id, stored_name, original_name, mime, size_bytes, created_datetime) VALUES (?, ?, 'x.png', 'image/png', 1, UTC_TIMESTAMP())")->execute([$s1, "$tag.png"]);
    $r = demoRemoveModule($conn, 'news');
    ok('the pack removes', ($r['removed'] ?? 0) > 0, json_encode($r));
    ok('every story, block, audience, read and demo topic it made is gone', !(int)$q("SELECT COUNT(*) FROM news_stories WHERE is_demo = 1")
        && !(int)$q("SELECT COUNT(*) FROM news_blocks WHERE is_demo = 1") && !(int)$q("SELECT COUNT(*) FROM news_reads WHERE is_demo = 1")
        && !(int)$q("SELECT COUNT(*) FROM news_audiences WHERE is_demo = 1") && !(int)$q("SELECT COUNT(*) FROM news_topics WHERE is_demo = 1"));
    $left = array_filter($files, fn($i) => is_file(fileStorePath('news-images', $i['story_id'] . '/' . $i['stored_name'])));
    ok('...the 14 demo photos are gone from the disk too', count($files) === 14 && !$left, count($left) . ' left');
    ok('...and the picture someone added to a demo story, row and file', !(int)$q("SELECT COUNT(*) FROM news_images WHERE stored_name = " . $conn->quote("$tag.png")) && !is_file("$dir/$tag.png"));
    ok('a real story and its topic are untouched', (int)$q("SELECT COUNT(*) FROM news_stories WHERE id = $real") === 1
        && (int)$q("SELECT COUNT(*) FROM news_blocks WHERE story_id = $real") === 1 && (int)$q("SELECT COUNT(*) FROM news_topics WHERE id = $realTopic") === 1);
    ok('demoRowCount says none are in', demoRowCount($conn, 'news') === 0);
} finally {
    if ($real) $conn->exec("DELETE FROM news_stories WHERE id = $real");
    if ($realTopic) $conn->exec("DELETE FROM news_topics WHERE id = $realTopic");
    foreach (glob(fileStorePath('news-images', '') . "*/$tag.png") ?: [] as $f) @unlink($f);
    if ($wasIn) { demoImportModule($conn, 'news'); echo "  (the News demo is imported again, as it was)\n"; }
    elseif (demoRowCount($conn, 'news') > 0) demoRemoveModule($conn, 'news');
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
