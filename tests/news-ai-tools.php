<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * News' AI tools (MCP and Talk - includes/mcp/tools.php): search_news, get_news_story and
 * news_attention. Read only, through NewsService with the key's company scope: a key limited to
 * one company never finds, opens or counts a story aimed only at another.
 *
 * Makes a second ZZ company FIRST - before anything has counted the companies (the company
 * scopes are cached for the run). NewsService::save() opens its own transactions, so this test
 * cannot wrap them in one: every row is a ZZ row, deleted in finally.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/news-ai-tools.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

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
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . str_replace("\n", "\n        ", $detail) : '') . "\n"; }
}

$tag = 'ZZNA' . bin2hex(random_bytes(2));
$other = 0; $stories = [];
try {
    // The second company, before anything asks how many companies there are.
    $conn->prepare("INSERT INTO tenants (name, slug, is_default, is_active) VALUES (?, ?, 0, 1)")->execute(["$tag company", strtolower("$tag-co")]);
    $other = (int)$conn->lastInsertId();

    require_once __DIR__ . '/../includes/services/news.php';
    require_once __DIR__ . '/../includes/mcp/tools.php';
    if (!NewsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
    $home = getDefaultTenantId($conn);
    ok('the install is multi-company for this run', isMultiTenant($conn));

    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $key = fn(?array $scope) => ['analyst_id' => $admin, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']], 'analyst_name' => 'ZZ'];
    $ctx = new ActorContext($admin, null, 'api');
    $mk = function (string $title, array $in, bool $publish = true) use ($conn, $ctx, &$stories): int {
        $id = NewsService::save($conn, $ctx, ['title' => $title] + $in);
        $stories[] = $id;
        if ($publish) NewsService::publish($conn, $ctx, $id);
        return $id;
    };
    $policy = $mk("$tag New password policy", ['summary' => "$tag Longer passwords from March", 'is_everyone' => true, 'confirm_required' => true, 'confirm_by' => '2020-01-31',
        'blocks' => [['type' => 'headline', 'content' => ['style' => 'gradient']],
                     ['type' => 'text', 'content' => ['html' => '<p>From March every password needs <strong>14 characters</strong>.</p>']],
                     ['type' => 'steps', 'content' => ['items' => ['Open the portal', 'Choose Change password']]],
                     ['type' => 'quote', 'content' => ['text' => 'Length beats complexity', 'by' => 'The security team']]]]);
    $otherOnly = $mk("$tag Other company picnic", ['is_everyone' => false, 'companies' => [$other], 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>Picnic</p>']]]]);
    $draft = $mk("$tag Draft about printers", ['is_everyone' => true, 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>x</p>']]]], false);
    $found = fn(string $txt, int $id) => strpos($txt, '#' . $id . ' ') !== false || strpos($txt, '#' . $id . ':') !== false;

    echo "\nThe tools are there\n";
    $defs = mcpTools();
    ok('search_news, get_news_story and news_attention are defined for the module, company-safe',
        ($defs['search_news']['module'] ?? '') === 'news' && ($defs['get_news_story']['module'] ?? '') === 'news'
        && ($defs['news_attention']['module'] ?? '') === 'news' && !empty($defs['get_news_story']['company_safe']));
    $talk = require __DIR__ . '/../lang/en/talk.php';
    $labels = [];
    array_walk_recursive($talk, function ($v, $k) use (&$labels) { $labels[$k] = $v; });
    ok('...and each has its Talk label', isset($labels['search_news'], $labels['get_news_story'], $labels['news_attention']));

    echo "\nCompanies: the key narrows\n";
    $all = mcpToolSearchNews($conn, ['q' => $tag], $admin, $key(null));
    ok('a key for every company finds the story for everyone and the other company\'s', $found($all, $policy) && $found($all, $otherOnly), $all);
    $mine = mcpToolSearchNews($conn, ['q' => $tag], $admin, $key([$home]));
    ok('a key for one company finds the story for everyone, not the other company\'s', $found($mine, $policy) && !$found($mine, $otherOnly), $mine);
    $g = mcpToolGetNewsStory($conn, ['story' => (string)$otherOnly], $admin, $key([$home]));
    ok('...and cannot open it by its number', str_starts_with($g, 'No story'), $g);

    echo "\nSearching and reading\n";
    ok('the default is live stories: the draft is not listed', !$found($all, $draft), $all);
    $d = mcpToolSearchNews($conn, ['q' => $tag, 'state' => 'draft'], $admin, $key(null));
    ok('...state draft finds it', $found($d, $draft) && !$found($d, $policy), $d);
    $g = mcpToolGetNewsStory($conn, ['story' => "$tag New password"], $admin, $key(null));
    ok('by words from its title: the story, block by block, as plain text', $found($g, $policy) && strpos($g, '14 characters') !== false
        && strpos($g, '<strong>') === false && strpos($g, '2. Choose Change password') !== false && strpos($g, 'Length beats complexity" - The security team') !== false, $g);
    ok('...with who it is for and how many still have to confirm', strpos($g, 'for everyone') !== false && preg_match('/\d+ still have to confirm/', $g) === 1, $g);
    $g = mcpToolGetNewsStory($conn, ['story' => $tag], $admin, $key(null));
    ok('words that match several stories ask which one', strpos($g, 'which one?') !== false, $g);

    echo "\nWhat needs attention\n";
    $a = mcpToolNewsAttention($conn, [], $admin, $key(null));
    $audience = NewsService::audienceSize($conn, $policy);
    ok('the counts, and the policy waiting for confirmation, overdue', strpos($a, 'News: ') === 0 && ($audience === 0 || (strpos($a, '#' . $policy . ' "') !== false && strpos($a, 'OVERDUE since 2020-01-31') !== false)), $a);
} finally {
    $in = implode(',', array_map('intval', $stories ?: [0]));
    $conn->exec("DELETE FROM news_stories WHERE id IN ($in)");
    $conn->exec("DELETE FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"));
    if ($other) $conn->exec("DELETE FROM tenants WHERE id = $other");
    ok('nothing left behind', !(int)$conn->query("SELECT COUNT(*) FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn());
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
