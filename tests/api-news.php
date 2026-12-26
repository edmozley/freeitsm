<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * News through the REST API (wiki News-Design), over the real web server: topics and templates,
 * write from a template, read, change (a PATCH keeps what it does not name), pictures (a picture
 * belongs to its story), who has read it, publish / withdraw / delete and their rules - and the
 * permissions: a read-only key cannot write, a key without news.publish cannot publish, a key
 * without news cannot read, and a key limited to one company sees and aims only there.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/api-news.php
 *
 * Makes ZZ API keys, a ZZ company and ZZ stories; removes them all (and their pictures) in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- " . substr($detail, 0, 400)) . "\n"; $ok ? $pass++ : $fail++; }
$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/file_stores.php';
require_once 'includes/services/news.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!NewsService::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }

$tag = 'ZZAN' . bin2hex(random_bytes(2));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$default = getDefaultTenantId($conn);
$rest = function (string $method, string $path, string $key, $body = null) use ($base): array {
    [$p, $q] = array_pad(explode('?', $path, 2), 2, '');
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($p) . ($q !== '' ? '&' . $q : ''));
    $h = ['Authorization: Bearer ' . $key];
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HEADER => true];
    if (is_array($body) && isset($body['__file'])) {
        $o[CURLOPT_POSTFIELDS] = ['image' => $body['__file']];   // multipart
    } elseif ($body !== null) {
        $h[] = 'Content-Type: application/json';
        $o[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    $o[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $bodyRaw = substr($raw, $hs);
    $j = strpos($type, 'json') !== false ? (json_decode($bodyRaw, true) ?: []) : ['raw' => $bodyRaw, 'type' => $type];
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $j];
};
$keys = []; $stories = []; $tenant = 0;
$mkKey = function (string $name, array $perms, ?array $companies = null) use ($conn, $admin, &$keys): string {
    $key = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
         ->execute([$name, substr($key, 0, 12), hash('sha256', $key), $admin, json_encode($perms), $companies === null ? null : json_encode($companies)]);
    $keys[] = (int)$conn->lastInsertId();
    return $key;
};
$png = function (int $r) use ($tag): string {
    $f = sys_get_temp_dir() . "/$tag-$r.png";
    $im = imagecreatetruecolor(40, 20);
    imagefill($im, 0, 0, imagecolorallocate($im, $r, 80, 160));
    imagepng($im, $f);
    return $f;
};

try {
    // A second company, so the company scope has something to narrow.
    $conn->prepare("INSERT INTO tenants (name, slug, is_default, is_active) VALUES (?, ?, 0, 1)")->execute(["$tag Co", strtolower("$tag-co")]);
    $tenant = (int)$conn->lastInsertId();

    $all  = ['news' => ['read', 'create', 'update', 'delete', 'publish']];
    $full = $mkKey("$tag full", $all);
    $draft = $mkKey("$tag draft", ['news' => ['read', 'create', 'update']]);
    $read = $mkKey("$tag read", ['news' => ['read']]);
    $none = $mkKey("$tag none", ['tickets' => ['read']]);
    $coB  = $mkKey("$tag coB", $all, [$tenant]);

    echo "Lists\n";
    [$st, $j] = $rest('GET', '/news/topics', $read);
    check('GET /news/topics lists the topics', $st === 200 && is_array($j['data'] ?? null), json_encode($j));
    [$st, $j] = $rest('GET', '/news/templates', $read);
    $ann = array_values(array_filter($j['data'] ?? [], fn($t) => $t['builtin_key'] === 'announcement'))[0] ?? null;
    check('GET /news/templates lists the templates that ship, with their block types', $st === 200 && $ann && $ann['block_types'] === ['headline', 'text', 'cta'] && !isset($ann['blocks']), json_encode($ann ?: $j));
    [$st, $j] = $rest('GET', '/news/templates/' . (int)($ann['id'] ?? 0), $read);
    check('GET /news/templates/{id} has its blocks', $st === 200 && count($j['data']['blocks'] ?? []) === 3, json_encode($j));
    [$st, $j] = $rest('GET', '/news/stories', $none);
    check('a key without news cannot read (403)', $st === 403, json_encode($j));

    echo "Write, read, change\n";
    [$st, $j] = $rest('POST', '/news/stories', $read, ['title' => "$tag no"]);
    check('a read-only key cannot write (403)', $st === 403, json_encode($j));
    [$st, $j] = $rest('POST', '/news/stories', $full, ['title' => "$tag Office move", 'summary' => "$tag summary", 'template_id' => $ann['id'] ?? 0]);
    $id = (int)($j['data']['id'] ?? 0);
    if ($id) $stories[] = $id;
    check('POST /news/stories writes a draft from the template (201): its blocks and template_id', $st === 201 && ($j['data']['state'] ?? '') === 'draft'
        && array_column($j['data']['blocks'] ?? [], 'type') === ['headline', 'text', 'cta'] && ($j['data']['template_id'] ?? 0) === (int)$ann['id'], json_encode($j));
    check('...for everyone, by default, for an all-company key', ($j['data']['is_everyone'] ?? null) === true && ($j['data']['can_publish'] ?? null) === true, json_encode($j['data'] ?? $j));
    [$st, $j] = $rest('POST', '/news/stories', $full, ['title' => "$tag bad", 'publish_at' => 'next Tuesday']);
    check('...and refuses a time that is not one (422)', $st === 422, json_encode($j));
    [$st, $j] = $rest('POST', '/news/stories', $full, ['title' => "$tag bad", 'template_id' => 999999999]);
    check('...or a template that does not exist (422)', $st === 422, json_encode($j));
    [$st, $j] = $rest('GET', "/news/stories/$id", $read);
    check('GET /news/stories/{id} has its blocks and audience', $st === 200 && count($j['data']['blocks'] ?? []) === 3 && isset($j['data']['audience']['people']), json_encode($j));
    [$st, $j] = $rest('GET', '/news/stories/999999999', $read);
    check('an unknown story is 404', $st === 404);
    [$st, $j] = $rest('PATCH', "/news/stories/$id", $full, ['title' => "$tag Office move: new date", 'is_pinned' => true]);
    check('PATCH changes what it names', $st === 200 && ($j['data']['title'] ?? '') === "$tag Office move: new date" && ($j['data']['is_pinned'] ?? null) === true, json_encode($j));
    check('...and keeps what it did not (summary, blocks)', ($j['data']['summary'] ?? '') === "$tag summary" && count($j['data']['blocks'] ?? []) === 3, json_encode($j['data'] ?? $j));
    [$st, $j] = $rest('PATCH', "/news/stories/$id", $full, ['template_id' => 1]);
    check('...but not template_id (422)', $st === 422);
    [$st, $j] = $rest('GET', "/news/stories?q=$tag+Office&state=draft", $read);
    check('GET /news/stories finds it by words and state', $st === 200 && in_array($id, array_column($j['data'] ?? [], 'id'), true) && isset($j['meta']['total']), json_encode($j));
    [$st, $j] = $rest('GET', '/news/stories?state=sideways', $read);
    check('...and refuses a made-up state (400)', $st === 400);

    echo "Pictures\n";
    [$st, $j] = $rest('POST', "/news/stories/$id/images", $full, ['__file' => new CURLFile($png(200), 'image/png', 'banner.png')]);
    $img = (int)($j['data']['id'] ?? 0);
    check('POST /news/stories/{id}/images stores a picture (201)', $st === 201 && $img > 0, json_encode($j));
    [$st, $j] = $rest('POST', "/news/stories/$id/images", $read, ['__file' => new CURLFile($png(201), 'image/png', 'x.png')]);
    check('...not with a read-only key (403)', $st === 403);
    [$st, $j] = $rest('PATCH', "/news/stories/$id", $full, ['blocks' => [['type' => 'headline', 'content' => ['image_id' => $img, 'style' => 'photo']],
        ['type' => 'text', 'content' => ['html' => '<p>We move on <strong>Monday</strong>.</p><script>alert(1)</script>']]]]);
    $html = $j['data']['blocks'][1]['content']['html'] ?? '';
    check('PATCH blocks puts the picture in the headline', $st === 200 && ($j['data']['blocks'][0]['content']['image_id'] ?? 0) === $img, json_encode($j));
    check('...and cleans the text as the editor does (no script)', strpos($html, '<strong>Monday</strong>') !== false && stripos($html, 'script') === false, $html);
    [$st, $j] = $rest('GET', "/news/stories/$id/images/$img/content", $read);
    check('GET .../images/{image_id}/content is the picture itself', $st === 200 && strpos($j['type'] ?? '', 'image/png') === 0 && substr($j['raw'] ?? '', 1, 3) === 'PNG', json_encode(['type' => $j['type'] ?? null]));

    // A second story, with its own picture: neither may borrow the other's.
    [$st, $j] = $rest('POST', '/news/stories', $full, ['title' => "$tag Other", 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>Other</p>']]]]);
    $other = (int)($j['data']['id'] ?? 0);
    if ($other) $stories[] = $other;
    [$st, $j] = $rest('GET', "/news/stories/$other/images/$img/content", $read);
    check("a picture is not served through another story (404)", $st === 404, json_encode($j));
    [$st, $j] = $rest('PATCH', "/news/stories/$other", $full, ['blocks' => [['type' => 'headline', 'content' => ['image_id' => $img]]]]);
    check("...nor put in another story's blocks (422)", $st === 422, json_encode($j));

    echo "Publish, read, withdraw, delete\n";
    [$st, $j] = $rest('POST', "/news/stories/$id/publish", $draft);
    check('a key without news.publish cannot publish (403)', $st === 403, json_encode($j));
    [$st, $j] = $rest('POST', "/news/stories/$id/publish", $full);
    check('POST .../publish puts it live', $st === 200 && ($j['data']['state'] ?? '') === 'live' && !empty($j['data']['published_at']), json_encode($j));
    [$st, $j] = $rest('PATCH', "/news/stories/$id", $draft, ['summary' => "$tag x"]);
    check('...a live story is changed only where the analyst may publish (a draft-only key still may: its analyst has Publish)', $st === 200, json_encode($j));
    [$st, $j] = $rest('GET', "/news/stories/$id/reads", $read);
    check('GET .../reads has the audience and the lists', $st === 200 && isset($j['data']['audience']) && is_array($j['data']['read'] ?? null) && is_array($j['data']['waiting'] ?? null), json_encode($j));
    [$st, $j] = $rest('DELETE', "/news/stories/$id", $full);
    check('a published story cannot be deleted (409)', $st === 409, json_encode($j));
    [$st, $j] = $rest('POST', "/news/stories/$id/withdraw", $full);
    check('POST .../withdraw takes it down', $st === 200 && ($j['data']['state'] ?? '') === 'withdrawn', json_encode($j));
    [$st, $j] = $rest('POST', "/news/stories/$id/withdraw", $full);
    check('...once (409)', $st === 409);
    $file = $conn->query("SELECT stored_name FROM news_images WHERE id = $img")->fetchColumn();
    [$st, $j] = $rest('DELETE', "/news/stories/$id", $full);
    check('DELETE removes a withdrawn story', $st === 200 && ($j['data']['deleted'] ?? null) === true, json_encode($j));
    check('...with its picture file', $file && !is_file(fileStorePath('news-images', $id . '/' . $file)));
    [$st, $j] = $rest('GET', "/news/stories/$id", $read);
    check('...and it is gone (404)', $st === 404);

    echo "The RSS feed\n";
    [$st, $j] = $rest('POST', '/news/stories', $full, ['title' => "$tag Default only", 'is_everyone' => false, 'companies' => [$default], 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>x</p>']]]]);
    $defOnly = (int)($j['data']['id'] ?? 0);
    if ($defOnly) $stories[] = $defOnly;
    check('(a story for the Default company only - counted as one company)', $st === 201 && $defOnly > 0 && ($j['data']['company_count'] ?? 0) === 1, json_encode($j));
    $feed = function (string $key) use ($base): array {
        $ch = curl_init("$base/self-service/news-rss.php?key=" . rawurlencode($key));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $b = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $b, (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
    };
    $ctx = new ActorContext(actorId: $admin, source: 'api');
    $before = NewsService::settings($conn);
    $beforeKey = NewsService::rssKey($conn);
    try {
        NewsService::saveSettings($conn, $ctx, ['rss_enabled' => false] + $before);
        [$st] = $feed($beforeKey ?: 'x');
        check('the feed is a 404 while it is off', $st === 404);
        $g = NewsService::saveSettings($conn, $ctx, ['rss_enabled' => true] + $before);
        $key = NewsService::rssKey($conn);
        check('switching it on makes a key - never part of settings(), which every writer is sent', strlen($key) === 40 && !array_key_exists('rss_key', $g) && !array_key_exists('rss_key', NewsService::settings($conn)));
        [$st] = $feed('wrong' . $key);
        check('a wrong key is a 404', $st === 404);
        [$st, $j] = $rest('POST', "/news/stories/$other/publish", $full);
        check('(the story for everyone is published)', $st === 200, json_encode($j));
        [$st, $j] = $rest('POST', "/news/stories/$defOnly/publish", $full);
        check('(and the Default-only one)', $st === 200, json_encode($j));
        [$st, $xml, $type] = $feed($key);
        $doc = @simplexml_load_string($xml);
        $titles = $doc ? array_map('strval', iterator_to_array($doc->channel->xpath('item/title') ?: [], false)) : [];
        check('the feed is RSS 2.0, with the live story for everyone', $st === 200 && strpos($type, 'application/rss+xml') === 0 && $doc && in_array("$tag Other", $titles, true), substr($xml, 0, 300));
        check('...but never a story aimed at a company', !in_array("$tag Default only", $titles, true), json_encode($titles));
        check("...nor a story's blocks (title, summary and link only)", strpos($xml, '<p>Other</p>') === false && strpos($xml, 'news.php?id=' . $other) !== false);
        NewsService::saveSettings($conn, $ctx, ['rss_new_key' => true, 'rss_enabled' => true] + $before);
        $newKey = NewsService::rssKey($conn);
        [$st] = $feed($key);
        [$st2] = $feed($newKey);
        check('Change gives a new key: the old address stops, the new one works', $newKey !== $key && $st === 404 && $st2 === 200);
    } finally {
        // Put the install's own feed setting and key back.
        NewsService::saveSettings($conn, $ctx, $before);
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('news_rss_key', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$beforeKey]);
        if ($beforeKey === '') $conn->exec("DELETE FROM system_settings WHERE setting_key = 'news_rss_key'");
    }

    echo "A key limited to one company\n";
    [$st, $j] = $rest('GET', "/news/stories/$defOnly", $coB);
    check("a story aimed outside the key's companies is 404 to it", $st === 404, json_encode($j));
    [$st, $j] = $rest('GET', '/news/stories?q=' . $tag, $coB);
    $seen = array_column($j['data'] ?? [], 'id');
    check("...and missing from its list, while everyone-stories show", $st === 200 && !in_array($defOnly, $seen, true) && in_array($other, $seen, true), json_encode($seen));
    // (With no audience at all it is a 422 "choose who it is for": a limited key's default is not everyone.)
    [$st, $j] = $rest('POST', '/news/stories', $coB, ['title' => "$tag coB everyone", 'is_everyone' => true]);
    if (!empty($j['data']['id'])) $stories[] = (int)$j['data']['id'];
    check('it cannot write a story for everyone (403)', $st === 403, json_encode($j));
    [$st, $j] = $rest('POST', '/news/stories', $coB, ['title' => "$tag coB default", 'is_everyone' => false, 'companies' => [$default]]);
    if (!empty($j['data']['id'])) $stories[] = (int)$j['data']['id'];
    check('...nor one for a company outside its scope (403)', $st === 403, json_encode($j));
    [$st, $j] = $rest('POST', '/news/stories', $coB, ['title' => "$tag coB own", 'is_everyone' => false, 'companies' => [$tenant]]);
    if (!empty($j['data']['id'])) $stories[] = (int)$j['data']['id'];
    check('...but can for its own company (201)', $st === 201 && ($j['data']['audience']['companies'] ?? []) === [$tenant], json_encode($j));
} finally {
    $in = implode(',', array_map('intval', $stories ?: [0]));
    foreach ($conn->query("SELECT story_id, stored_name FROM news_images WHERE story_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $p = fileStorePath('news-images', (int)$f['story_id'] . '/' . basename($f['stored_name']));
        if (is_file($p)) @unlink($p);
    }
    foreach ($stories as $sid) { $d = fileStorePath('news-images', (string)(int)$sid); if (is_dir($d)) @rmdir($d); }
    $conn->exec("DELETE FROM news_images WHERE story_id IN ($in)");
    $conn->exec("DELETE FROM news_stories WHERE id IN ($in)");
    $conn->exec("DELETE FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"));
    if ($keys) $conn->exec('DELETE FROM api_keys WHERE id IN (' . implode(',', $keys) . ')');
    if ($tenant) $conn->exec("DELETE FROM tenants WHERE id = $tenant");
    foreach (glob(sys_get_temp_dir() . "/$tag-*.png") as $f) @unlink($f);
    $left = (int)$conn->query("SELECT COUNT(*) FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn();
    check('nothing left behind', $left === 0 && !(int)$conn->query("SELECT COUNT(*) FROM api_keys WHERE name LIKE " . $conn->quote("$tag%"))->fetchColumn());
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
