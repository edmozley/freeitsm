<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * News, stage 1 (wiki News-Design): the service rules. Blocks are cleaned to their shape (no
 * script, http(s) links only), Write and Publish are separate, a live story needs Publish to
 * change, an analyst limited to some companies may only aim at those (TRAP in NewsService),
 * who each story reaches on the portal (everyone / companies / groups / both), scheduled and
 * expired worked out from the times, reads and "I've read this", pictures belong to their own
 * story, withdraw before delete, templates keep the shape but never the pictures.
 *
 * TRAP: it creates a second company FIRST - isMultiTenant() and the company scopes are cached
 * for the request, so the install must be multi-company before anything asks.
 * Everything is a ZZ row, deleted in `finally`.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/news.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/news.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!NewsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function ok(string $what, bool $good, $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
function refused(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
}

$tag = 'ZZNEWS' . bin2hex(random_bytes(2));
$made = ['tenant' => 0, 'analysts' => [], 'roles' => [], 'users' => [], 'stories' => [], 'topics' => [], 'templates' => [], 'provider' => 0, 'group' => 0];

try {
    // A second company before anything asks whether the install has more than one.
    $conn->prepare("INSERT INTO tenants (name, slug, is_default, is_active) VALUES (?, ?, 0, 1)")->execute(["$tag Co", strtolower("$tag-co")]);
    $coB = $made['tenant'] = (int)$conn->lastInsertId();
    $coA = getDefaultTenantId($conn);

    $mkAnalyst = function (string $user, array $caps, bool $all = true) use ($conn, &$made, $tag) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, ?)")
             ->execute(["$tag$user", "$tag $user", strtolower("$tag$user@example.invalid"), (int)$all]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        if ($caps) {
            $conn->prepare("INSERT INTO rbac_roles (name, is_active) VALUES (?, 1)")->execute(["$tag role $user"]);
            $rid = $made['roles'][] = (int)$conn->lastInsertId();
            foreach ($caps as $c) $conn->prepare("INSERT INTO rbac_role_capabilities (role_id, capability_key) VALUES (?, ?)")->execute([$rid, $c]);
            $conn->prepare("INSERT INTO rbac_analyst_roles (analyst_id, role_id) VALUES (?, ?)")->execute([$id, $rid]);
        }
        return $id;
    };
    $writer = $mkAnalyst('writer', [capKey(Cap::NEWS_WRITE)]);
    $pub = $mkAnalyst('pub', [capKey(Cap::NEWS_PUBLISH)]);
    $plain = $mkAnalyst('plain', []);
    $lim = $mkAnalyst('lim', [capKey(Cap::NEWS_PUBLISH)], false);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$lim, $coB]);
    $ctx = fn(int $id) => new ActorContext($id, null, 'ui', 'en', 'ZZ');
    [$wc, $pc, $nc, $lc] = [$ctx($writer), $ctx($pub), $ctx($plain), $ctx($lim)];

    $mkUser = function (string $n, ?int $tenant) use ($conn, &$made, $tag) {
        $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute([strtolower("$tag$n@example.invalid"), "$tag $n", $tenant]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $uA = $mkUser('a', null);     // no company = the Default company's
    $uB = $mkUser('b', $coB);
    $uG = $mkUser('g', null);     // will be in the group
    $group = 0;
    try {
        $conn->prepare("INSERT INTO auth_providers (display_name, protocol, enabled) VALUES (?, 'ldap', 0)")->execute(["$tag dir"]);
        $made['provider'] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO directory_groups (provider_id, external_id, display_name, is_active) VALUES (?, ?, ?, 1)")->execute([$made['provider'], "$tag-g", "$tag Group"]);
        $group = $made['group'] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$group, $uG]);
    } catch (Throwable $e) { echo "  (no directory group: " . $e->getMessage() . ")\n"; }

    $blocks = [['type' => 'headline', 'content' => ['style' => 'gradient']], ['type' => 'text', 'content' => ['html' => '<p>Hello</p>']]];
    $story = function (ActorContext $c, array $in) use ($conn, &$made, $tag, $blocks) {
        $id = NewsService::save($conn, $c, $in + ['title' => "$tag story", 'blocks' => $blocks]);
        $made['stories'][] = $id;
        return $id;
    };

    echo "Seeded by Database Verification\n";
    ok('two topics or more', count(NewsService::topics($conn, true)) >= 2);
    $keys = array_column(NewsService::templates($conn), 'builtin_key');
    ok('the seven templates ship', !array_diff(['announcement', 'maintenance', 'policy', 'starters', 'event', 'newsletter', 'security'], $keys), $keys);
    ok('seeding again adds none', NewsService::seedTemplates($conn) === 0);
    $policy = array_values(array_filter(NewsService::templates($conn), fn($t) => $t['builtin_key'] === 'policy'))[0];
    ok('Policy change asks for read confirmation', $policy['options']['confirm'] === true);

    echo "\nBlocks\n";
    $t = NewsService::cleanBlock(['type' => 'text', 'content' => ['html' => '<p>Hi<script>alert(1)</script><a href="javascript:x()" onclick="y()">x</a></p>']]);
    ok('text is cleaned: no script, no handler, no javascript: link', stripos($t['content']['html'], 'script') === false && stripos($t['content']['html'], 'onclick') === false && stripos($t['content']['html'], 'javascript') === false, $t);
    ok('an unknown block type is refused', refused(fn() => NewsService::cleanBlock(['type' => 'html', 'content' => []])) === 'invalid_field');
    ok('a button link that is not http(s) or mailto is refused', refused(fn() => NewsService::cleanBlock(['type' => 'cta', 'content' => ['kind' => 'url', 'url' => 'javascript:alert(1)']])) === 'invalid_field');
    $f = NewsService::cleanBlock(['type' => 'facts', 'content' => ['items' => array_fill(0, 7, ['value' => '9', 'label' => 'x']), 'extra' => 'dropped']]);
    ok('key facts keep at most four, and nothing outside the shape', count($f['content']['items']) === 4 && !isset($f['content']['extra']));
    ok('an event date must be a date', refused(fn() => NewsService::cleanBlock(['type' => 'event', 'content' => ['date' => 'next Tuesday']])) === 'invalid_field');
    $g = NewsService::cleanBlock(['type' => 'gallery', 'content' => ['images' => array_fill(0, 9, ['image_id' => 5])]]);
    ok('a gallery holds at most six pictures', count($g['content']['images']) === 6);

    echo "\nWho may write and publish\n";
    ok('no permission: cannot write', refused(fn() => NewsService::save($conn, $nc, ['title' => "$tag x", 'blocks' => $blocks])) === 'forbidden');
    $draft = $story($wc, ['is_everyone' => true]);
    ok('Write saves a draft', NewsService::get($conn, $writer, $draft)['state'] === 'draft');
    ok('...but cannot publish it', refused(fn() => NewsService::publish($conn, $wc, $draft)) === 'forbidden');
    ok('a story for nobody is refused', refused(fn() => NewsService::save($conn, $wc, ['title' => "$tag x", 'is_everyone' => false])) === 'missing_field');
    $live = NewsService::publish($conn, $pc, $draft);
    ok('Publish puts it live', $live['state'] === 'live');
    ok('Write cannot change a live story', refused(fn() => NewsService::save($conn, $wc, ['id' => $draft, 'title' => "$tag changed"])) === 'forbidden');
    NewsService::save($conn, $pc, ['id' => $draft, 'title' => "$tag changed"]);
    ok('Publish can', NewsService::get($conn, $pub, $draft)['title'] === "$tag changed");
    ok('a published story cannot be deleted', refused(fn() => NewsService::delete($conn, $pc, $draft)) === 'conflict');
    $none = NewsService::save($conn, $wc, ['title' => "$tag empty", 'is_everyone' => true, 'blocks' => []]);
    $made['stories'][] = $none;
    ok('a story with no blocks cannot be published', refused(fn() => NewsService::publish($conn, $pc, $none)) === 'missing_field');

    echo "\nAn analyst limited to one company\n";
    ok('cannot aim at everyone', refused(fn() => NewsService::save($conn, $lc, ['title' => "$tag x", 'is_everyone' => true])) === 'forbidden');
    ok('cannot aim at a company they do not look after', refused(fn() => NewsService::save($conn, $lc, ['title' => "$tag x", 'is_everyone' => false, 'companies' => [$coA]])) === 'forbidden');
    if ($group) ok('cannot aim at a group alone (it reaches across companies)', refused(fn() => NewsService::save($conn, $lc, ['title' => "$tag x", 'is_everyone' => false, 'groups' => [$group]])) === 'forbidden');
    $bStory = $story($lc, ['is_everyone' => false, 'companies' => [$coB]]);
    ok('can aim at their own company', NewsService::get($conn, $lim, $bStory)['audience']['companies'] === [$coB]);
    $aStory = $story($pc, ['is_everyone' => false, 'companies' => [$coA]]);
    ok('cannot see a story aimed only at another company', !NewsService::canSee($conn, $lim, $aStory) && refused(fn() => NewsService::get($conn, $lim, $aStory)) === 'not_found');
    ok('can see a story for everyone, but not change it', NewsService::canSee($conn, $lim, $draft) && NewsService::get($conn, $lim, $draft)['can_edit'] === false);
    ok('the list leaves out the other company\'s story', !in_array($aStory, array_column(NewsService::listFor($conn, $lim), 'id'), true));

    echo "\nWho sees what on the portal\n";
    NewsService::publish($conn, $lc, $bStory);
    NewsService::publish($conn, $pc, $aStory);
    $sees = fn(int $u, int $s) => NewsService::userCanSee($conn, $u, $s);
    ok('everyone: all three people', $sees($uA, $draft) && $sees($uB, $draft) && $sees($uG, $draft));
    ok('a company: its people only', $sees($uB, $bStory) && !$sees($uA, $bStory));
    ok('a person with no company counts as the Default company\'s', $sees($uA, $aStory) && !$sees($uB, $aStory));
    if ($group) {
        $gStory = $story($pc, ['is_everyone' => false, 'groups' => [$group]]);
        NewsService::publish($conn, $pc, $gStory);
        ok('a group: its members only', $sees($uG, $gStory) && !$sees($uA, $gStory) && !$sees($uB, $gStory));
        $both = $story($pc, ['is_everyone' => false, 'companies' => [$coB], 'groups' => [$group]]);
        NewsService::publish($conn, $pc, $both);
        ok('a company and a group: only people in both (nobody here)', !$sees($uG, $both) && !$sees($uB, $both));
    }
    ok('the portal list holds only what the person may see', !in_array($bStory, array_column(NewsService::forUser($conn, $uA), 'id'), true)
        && in_array($bStory, array_column(NewsService::forUser($conn, $uB), 'id'), true));
    ok('a draft is never on the portal', !$sees($uA, $none));

    echo "\nScheduled and expired\n";
    $later = $story($pc, ['is_everyone' => true, 'publish_at_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]);
    NewsService::publish($conn, $pc, $later);
    ok('a future start is scheduled, and not on the portal yet', NewsService::get($conn, $pub, $later)['state'] === 'scheduled' && !$sees($uA, $later));
    $gone = $story($pc, ['is_everyone' => true, 'publish_at_utc' => gmdate('Y-m-d H:i:s', time() - 7200), 'expire_at_utc' => gmdate('Y-m-d H:i:s', time() - 60)]);
    NewsService::publish($conn, $pc, $gone);
    ok('a past end is expired, and gone from the portal', NewsService::get($conn, $pub, $gone)['state'] === 'expired' && !$sees($uA, $gone));
    ok('an end before the start is refused', refused(fn() => NewsService::save($conn, $pc, ['id' => $later, 'expire_at_utc' => gmdate('Y-m-d H:i:s', time() + 60)])) === 'invalid_field');
    ok('a time that is not one is refused', refused(fn() => NewsService::save($conn, $pc, ['id' => $later, 'publish_at_utc' => 'soon'])) === 'invalid_field');

    echo "\nReads and \"I've read this\"\n";
    $pol = $story($pc, ['is_everyone' => false, 'companies' => [$coB], 'confirm_required' => true, 'confirm_by' => gmdate('Y-m-d', time() - 86400)]);
    NewsService::publish($conn, $pc, $pol);
    ok('a story that does not ask cannot be confirmed', refused(fn() => NewsService::confirm($conn, $uA, $draft)) === 'conflict');
    ok('someone it is not for cannot confirm it', refused(fn() => NewsService::confirm($conn, $uA, $pol)) === 'not_found');
    $un = NewsService::unconfirmedForUser($conn, $uB);
    ok('it waits for confirmation, overdue', ($un[0]['id'] ?? 0) === $pol && $un[0]['overdue'] === true, $un);
    $s = NewsService::storyForUser($conn, $uB, $pol);
    ok('opening it records the read', $s !== null && (int)$conn->query("SELECT COUNT(*) FROM news_reads WHERE story_id = $pol AND user_id = $uB")->fetchColumn() === 1 && !$s['is_confirmed']);
    $r1 = NewsService::readers($conn, $pub, $pol);
    ok('the writer sees who has not confirmed', $r1['waiting_count'] >= 1 && in_array($uB, array_column($r1['waiting'], 'user_id'), true), $r1);
    $when = NewsService::confirm($conn, $uB, $pol);
    $again = NewsService::confirm($conn, $uB, $pol);
    ok('confirming records the time, once', $when !== '' && $when === $again);
    ok('and it no longer waits', !in_array($pol, array_column(NewsService::unconfirmedForUser($conn, $uB), 'id'), true)
        && !in_array($uB, array_column(NewsService::readers($conn, $pub, $pol)['waiting'], 'user_id'), true));
    ok('a story someone may not see is not returned', NewsService::storyForUser($conn, $uA, $pol) === null);

    echo "\nPictures belong to their story\n";
    $conn->prepare("INSERT INTO news_images (story_id, stored_name, mime, size_bytes) VALUES (?, 'zz.png', 'image/png', 1)")->execute([$aStory]);
    $otherImg = (int)$conn->lastInsertId();
    ok('a picture from another story is refused', refused(fn() => NewsService::save($conn, $pc, ['id' => $later, 'blocks' => [['type' => 'headline', 'content' => ['image_id' => $otherImg, 'style' => 'image']]]])) === 'invalid_field');
    NewsService::save($conn, $pc, ['id' => $aStory, 'blocks' => [['type' => 'headline', 'content' => ['image_id' => $otherImg, 'style' => 'image']], ['type' => 'text', 'content' => ['html' => '<p>x</p>']]]]);
    ok('its own picture is accepted, and shows as the list picture', (NewsService::forUser($conn, $uA)[array_search($aStory, array_column(NewsService::forUser($conn, $uA), 'id'))]['image_id'] ?? 0) === $otherImg);

    echo "\nWithdraw, delete\n";
    NewsService::withdraw($conn, $pc, $later);
    ok('a withdrawn story is off the portal', NewsService::get($conn, $pub, $later)['state'] === 'withdrawn');
    NewsService::delete($conn, $pc, $later);
    ok('and can then be deleted', !NewsService::canSee($conn, $pub, $later));
    ok('Write cannot withdraw', refused(fn() => NewsService::withdraw($conn, $wc, $draft)) === 'forbidden');

    echo "\nTemplates and topics\n";
    $tid = NewsService::saveTemplate($conn, $pc, ['name' => "$tag template", 'options' => ['pinned' => 1, 'expire' => 'event'],
        'blocks' => [['type' => 'headline', 'content' => ['image_id' => 77, 'style' => 'image']], ['type' => 'gallery', 'content' => ['images' => [['image_id' => 77]]]]]]);
    $made['templates'][] = $tid;
    $tp = NewsService::template($conn, $tid);
    ok('a template keeps the shape and never the pictures', $tp['blocks'][0]['content']['image_id'] === null && $tp['blocks'][1]['content']['images'] === [] && $tp['options']['pinned']);
    $ev = $story($pc, ['is_everyone' => true, 'template_id' => $tid, 'blocks' => [['type' => 'event', 'content' => ['title' => 'Party', 'date' => gmdate('Y-m-d', time() + 5 * 86400)]]]]);
    NewsService::publish($conn, $pc, $ev);
    ok('a story from a template that comes down after its event gets that end', substr((string)NewsService::get($conn, $pub, $ev)['expire_at_utc'], 0, 10) === gmdate('Y-m-d', time() + 5 * 86400));
    $top = $made['topics'][] = NewsService::saveTopic($conn, $pc, ['name' => "$tag topic", 'colour' => '#123456']);
    ok('a topic colour must be a colour', refused(fn() => NewsService::saveTopic($conn, $pc, ['name' => "$tag t2", 'colour' => 'red'])) === 'invalid_field');
    NewsService::save($conn, $pc, ['id' => $draft, 'topic_id' => $top]);
    ok('the portal list filters by topic', array_column(NewsService::forUser($conn, $uA, ['topic_id' => $top]), 'id') === [$draft]);

    echo "\nDashboard\n";
    $d = NewsService::dashboard($conn, $pub);
    ok('the dashboard counts live stories and confirmations outstanding', $d['counts']['live'] >= 4 && isset($d['counts']['confirmations_outstanding']), $d['counts']);
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $st = $in($made['stories']);
    $conn->exec("DELETE FROM news_images WHERE story_id IN ($st)");
    $conn->exec("DELETE FROM news_stories WHERE id IN ($st)");
    $conn->exec("DELETE FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"));
    $conn->exec('DELETE FROM news_templates WHERE id IN (' . $in($made['templates']) . ')');
    $conn->exec('DELETE FROM news_topics WHERE id IN (' . $in($made['topics']) . ')');
    if ($made['group']) $conn->exec('DELETE FROM directory_groups WHERE id = ' . (int)$made['group']);
    if ($made['provider']) $conn->exec('DELETE FROM auth_providers WHERE id = ' . (int)$made['provider']);
    $conn->exec('DELETE FROM users WHERE id IN (' . $in($made['users']) . ')');
    $an = $in($made['analysts']);
    $conn->exec("DELETE FROM rbac_analyst_roles WHERE analyst_id IN ($an)");
    $conn->exec('DELETE FROM rbac_role_capabilities WHERE role_id IN (' . $in($made['roles']) . ')');
    $conn->exec('DELETE FROM rbac_roles WHERE id IN (' . $in($made['roles']) . ')');
    $conn->exec("DELETE FROM analyst_tenant_access WHERE analyst_id IN ($an)");
    $conn->exec("DELETE FROM analysts WHERE id IN ($an)");
    if ($made['tenant']) $conn->exec('DELETE FROM tenants WHERE id = ' . (int)$made['tenant']);
    $left = (int)$conn->query("SELECT COUNT(*) FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM analysts WHERE username LIKE " . $conn->quote("$tag%"))->fetchColumn();
    echo "\n" . ($left ? "  FAIL  $left test rows were left behind\n" : "  cleaned up\n");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
