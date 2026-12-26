<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * News in the rest of FreeITSM (wiki News-Design, New-Module-Checklist rows 13, 15, 16, 17):
 * a story's link (entityLink), its hover preview (recordPreview), its place in the recent trail
 * (recentTrailLabels) and in Global Search / the command palette (api/system/global_search.php,
 * over HTTP with a forged session) - each one gated by NewsService's own rule, so a story aimed
 * only at a company the analyst cannot see is never named, previewed or found.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/news-links.php
 *
 * Makes a second ZZ company FIRST (company scopes are cached for the run), a ZZ analyst who
 * reaches only that company, and ZZ stories; deletes them all in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE (the database config.php uses) and FREEITSM_TEST_URL.\n";
    exit(0);
}
$pass = 0; $fail = 0;
function ok(string $what, bool $good, string $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . $detail : '') . "\n"; }
}
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');
$tag = 'ZZNL' . bin2hex(random_bytes(2));
$other = 0; $lim = 0; $stories = []; $sessions = [];
try {
    $conn->prepare("INSERT INTO tenants (name, slug, is_default, is_active) VALUES (?, ?, 0, 1)")->execute(["$tag company", strtolower("$tag-co")]);
    $other = (int)$conn->lastInsertId();
    require_once 'includes/i18n.php';
    require_once 'includes/services/news.php';
    require_once 'includes/entity_links.php';
    require_once 'includes/record_preview.php';
    require_once 'includes/recent_trail.php';
    if (!NewsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
    $home = getDefaultTenantId($conn);
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    // An analyst who reaches only the second company.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 0)")
         ->execute([strtolower("$tag-lim"), "$tag Limited", strtolower("$tag-lim@example.invalid")]);
    $lim = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$lim, $other]);

    $ctx = new ActorContext($admin, null, 'api');
    $mk = function (string $title, array $in) use ($conn, $ctx, &$stories): int {
        $id = NewsService::save($conn, $ctx, ['title' => $title, 'summary' => "$title summary", 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>x</p>']]]] + $in);
        NewsService::publish($conn, $ctx, $id);
        return $stories[] = $id;
    };
    $homeOnly = $mk("$tag Home office closure", ['is_everyone' => false, 'companies' => [$home], 'confirm_required' => true]);
    $everyone = $mk("$tag Holiday hours", ['is_everyone' => true]);

    echo "\nLinks\n";
    ok('entityLink(news_story) opens the story', entityLink('news_story', $homeOnly) === "news/edit.php?id=$homeOnly");
    ok('...and news_story is one of the known link types', in_array('news_story', entityLinkTypes(), true));

    echo "\nHover preview\n";
    $p = recordPreview($conn, $admin, 'news_story', $homeOnly);
    ok('a preview: its title, state, who it is for, reads and confirmations, and its summary', $p && $p['heading'] === "$tag Home office closure"
        && $p['url'] === "news/edit.php?id=$homeOnly" && $p['lead'] === "$tag Home office closure summary"
        && in_array('1 companies', array_column($p['fields'], 'value'), true), json_encode($p));
    ok('an analyst who cannot see the story gets no preview (as for one that does not exist)', recordPreview($conn, $lim, 'news_story', $homeOnly) === null);
    ok('...but does for a story for everyone', recordPreview($conn, $lim, 'news_story', $everyone) !== null);
    ok('no preview for a story that does not exist', recordPreview($conn, $admin, 'news_story', 999999999) === null);

    echo "\nRecently viewed\n";
    $rows = [['entity_type' => 'news_story', 'entity_id' => $homeOnly], ['entity_type' => 'news_story', 'entity_id' => $everyone]];
    $l = recentTrailLabels($conn, $admin, $rows);
    ok('the trail names a story by its title', ($l["news_story:$homeOnly"] ?? '') === "$tag Home office closure", json_encode($l));
    $l = recentTrailLabels($conn, $lim, $rows);
    ok('...and drops one the analyst may no longer see', !isset($l["news_story:$homeOnly"]) && isset($l["news_story:$everyone"]), json_encode($l));

    echo "\nThe person page\n";
    require_once 'includes/people.php';
    require_once 'people/includes/render.php';
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute([strtolower("$tag-p@example.invalid"), "$tag Person", $home]);
    $person = (int)$conn->lastInsertId();
    // (Other stories on the install may ask this person too - each check looks at the test story's own row.)
    $row = fn($n) => $n ? (array_values(array_filter($n['rows'], fn($r) => $r['id'] === $homeOnly))[0] ?? null) : null;
    $d = personDetail($conn, $admin, $person);
    $n = $d['sections']['news'] ?? null;
    $r = $row($n);
    ok('a person in the company gets a News to confirm card: the story asking them, waiting', $r && $r['state'] === 'waiting'
        && $r['url'] === "news/edit.php?id=$homeOnly" && $n['open'] >= 1, json_encode($n));
    $html = pplSections($d['sections'], true) . pplStats($d['sections'], true);
    ok('...drawn on the page, with its count', strpos($html, 'id="sec-news"') !== false && strpos($html, "$tag Home office closure") !== false
        && strpos($html, $n['open'] . ' waiting of ' . $n['total']) !== false);
    NewsService::confirm($conn, $person, $homeOnly);
    $n2 = personDetail($conn, $admin, $person)['sections']['news'] ?? null;
    ok('...once they confirm, it says so and one fewer is waiting', ($row($n2)['state'] ?? '') === 'confirmed' && $n2['open'] === $n['open'] - 1, json_encode($n2));
    // (Opening a person needs their company, and a story reaches a person only through their company,
    // so readerSql() there is a second lock; an analyst outside the company gets no person at all.)
    ok('an analyst outside the company of the person gets no person page, so no stories', personDetail($conn, $lim, $person) === null);
    $conn->exec("DELETE FROM news_reads WHERE user_id = $person");
    $conn->exec("DELETE FROM users WHERE id = $person");

    echo "\nGlobal Search and the command palette\n";
    $search = function (int $who, string $q) use ($base, $sessDir, &$sessions): array {
        $sid = 'zznl' . bin2hex(random_bytes(10));
        $sessions[] = $sid;
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";csrf_token|s:64:"' . str_repeat('a', 64) . '";');
        $ch = curl_init("$base/api/system/global_search.php?q=" . rawurlencode($q));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sid, CURLOPT_TIMEOUT => 30]);
        $j = json_decode((string)curl_exec($ch), true) ?: [];
        return array_values(array_filter($j['results'] ?? [], fn($r) => ($r['type'] ?? '') === 'news_story'));
    };
    $r = $search($admin, $tag);
    $ids = array_column($r, 'id');
    ok('search finds the stories, typed news_story, with their link', in_array($homeOnly, $ids, true) && in_array($everyone, $ids, true)
        && ($r[0]['url'] ?? '') !== '' && ($r[0]['module'] ?? '') === 'news', json_encode($r));
    $r = $search($lim, $tag);
    $ids = array_column($r, 'id');
    ok('...an analyst who cannot see one does not find it, but finds the story for everyone', !in_array($homeOnly, $ids, true) && in_array($everyone, $ids, true), json_encode($ids));
    $js = (string)file_get_contents('assets/js/command-palette.js');
    ok('the palette has an icon, a label and a group for news_story', strpos($js, 'ICONS.news_story') !== false && strpos($js, "cp('type_news_story'") !== false
        && strpos($js, "cp('group_news_story'") !== false && strpos($js, "'shipment', 'news_story', 'major_incident'") !== false);
} finally {
    foreach ($sessions as $sid) @unlink("$sessDir/sess_$sid");
    $in = implode(',', array_map('intval', $stories ?: [0]));
    $conn->exec("DELETE FROM news_stories WHERE id IN ($in)");
    $conn->exec("DELETE FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"));
    if ($lim) { $conn->exec("DELETE FROM analyst_tenant_access WHERE analyst_id = $lim"); $conn->exec("DELETE FROM analysts WHERE id = $lim"); }
    if ($other) $conn->exec("DELETE FROM tenants WHERE id = $other");
    ok('nothing left behind', !(int)$conn->query("SELECT COUNT(*) FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn());
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
