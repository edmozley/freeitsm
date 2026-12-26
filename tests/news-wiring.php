<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * News wired into the rest of FreeITSM (wiki News-Design, New-Module-Checklist rows 18-20):
 *   - workflows: news_story.published / .withdrawn are triggers of the News module, and a ZZ
 *     workflow on .published runs with the story in its payload (title, who it is for, links);
 *   - notifications: the writer is told when SOMEONE ELSE publishes or withdraws their story -
 *     never when they did it themselves;
 *   - Watchtower: the News card's figures are the Dashboard's, and the browser-extension card
 *     says the same.
 *
 * TRAP: WorkflowEngine writes through its OWN connection, so nothing here is in a transaction:
 * ZZ rows, deleted in finally.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/news-wiring.php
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
require_once 'includes/i18n.php';
require_once 'includes/services/news.php';
require_once 'includes/services/notifications.php';
require_once 'workflow/includes/engine.php';
require_once 'includes/watchtower_queries.php';
require_once 'includes/watchtower_extension_cards.php';
if (!NewsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$tag = 'ZZNW' . bin2hex(random_bytes(2));
$stories = []; $wf = 0; $editor = 0;
try {
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    // A second administrator: the one who publishes what the first wrote.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 1, 1, 1)")
         ->execute([strtolower("$tag-ed"), "$tag Editor", strtolower("$tag-ed@example.invalid")]);
    $editor = (int)$conn->lastInsertId();
    $writer = new ActorContext($admin, null, 'api', 'en', 'ZZ Writer');
    $pub = new ActorContext($editor, null, 'api', 'en', "$tag Editor");
    $mk = function (string $title) use ($conn, $writer, &$stories): int {
        $id = NewsService::save($conn, $writer, ['title' => $title, 'is_everyone' => true, 'blocks' => [['type' => 'text', 'content' => ['html' => '<p>x</p>']]]]);
        return $stories[] = $id;
    };

    echo "\nWorkflows\n";
    $triggers = WorkflowEngine::TRIGGER_MODULES;
    ok('news_story triggers belong to the News module (they stop while it is switched off)', ($triggers['news_story'] ?? '') === 'news');
    $fields = WorkflowEngine::availableFields('news_story.published');
    ok('...and offer the story\'s fields to conditions', in_array('news_story.title', $fields, true) && in_array('news_story.companies', $fields, true)
        && WorkflowEngine::availableFields('news_story.withdrawn') === $fields);
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'news_story.published', '[]', '[]', 1)")->execute(["$tag published"]);
    $wf = (int)$conn->lastInsertId();
    $s1 = $mk("$tag Canteen reopens");
    NewsService::publish($conn, $pub, $s1);
    $run = $conn->query("SELECT trigger_payload, tenant_id FROM workflow_executions WHERE workflow_id = $wf ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $p = $run ? (json_decode((string)$run['trigger_payload'], true) ?: []) : [];
    ok('a workflow on "A news story is published" runs, with the story in its payload', ($p['news_story']['id'] ?? 0) === $s1
        && ($p['news_story']['title'] ?? '') === "$tag Canteen reopens" && ($p['news_story']['state'] ?? '') === 'live'
        && ($p['news_story']['portal_url'] ?? '') === "self-service/news.php?id=$s1" && ($p['news_story']['by']['id'] ?? 0) === $editor, json_encode($p));
    ok('...filed under no company (a story belongs to none)', $run && $run['tenant_id'] === null, json_encode($run));

    echo "\nNotifications\n";
    $note = fn(int $story, string $type) => (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $admin AND entity_type = 'news_story' AND entity_id = $story AND event_type = " . $conn->quote($type))->fetchColumn();
    ok('news_story.published and .withdrawn are notification types, on by default', isset(NotificationsService::types()['news_story.published'], NotificationsService::types()['news_story.withdrawn']));
    ok('the writer is told when someone else publishes their story', $note($s1, 'news_story.published') === 1);
    NewsService::withdraw($conn, $pub, $s1);
    ok('...and when someone else withdraws it', $note($s1, 'news_story.withdrawn') === 1);
    $s2 = $mk("$tag Own story");
    NewsService::publish($conn, $writer, $s2);
    NewsService::withdraw($conn, $writer, $s2);
    ok('nobody is told about what they did themselves', $note($s2, 'news_story.published') === 0 && $note($s2, 'news_story.withdrawn') === 0);
    $label = t('common.notifications.event.news_story.published');
    ok('...and each type has its label', strpos($label, 'common.') !== 0, $label);

    echo "\nWatchtower\n";
    $wt = NewsService::watchtowerSummary($conn, $admin);
    $dash = NewsService::dashboard($conn, $admin)['counts'];
    ok("the News card's figures are the Dashboard's", $wt['allowed'] && $wt['overdue'] === $dash['confirmations_overdue'] && $wt['outstanding'] === $dash['confirmations_outstanding']
        && $wt['live'] === $dash['live'] && $wt['draft'] === $dash['draft'], json_encode([$wt, $dash]));
    $data = getWatchtowerData($conn, $admin);
    ok('Watchtower carries it, and shows the card', ($data['news']['allowed'] ?? false) === true && (($data['cards']['news'] ?? true) !== false), json_encode($data['news'] ?? null));
    $ext = wtExtNews($data['news']);
    ok('...the browser extension\'s card says the same', $ext && $ext['title'] === t('watchtower.cards.news') && count($ext['metrics']) === 3
        && (string)$ext['metrics'][0]['value'] === (string)$wt['overdue'], json_encode($ext));
    ok('...and the card is in the registry, impersonal (the team\'s to chase)', isset(wtCardRegistry()['news']) && !wtCardCanScope('news'));
} finally {
    if ($wf) { $conn->exec("DELETE FROM workflow_executions WHERE workflow_id = $wf"); $conn->exec("DELETE FROM workflows WHERE id = $wf"); }
    $in = implode(',', array_map('intval', $stories ?: [0]));
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'news_story' AND entity_id IN ($in)");
    $conn->exec("DELETE FROM news_stories WHERE id IN ($in)");
    if ($editor) $conn->exec("DELETE FROM analysts WHERE id = $editor");
    ok('nothing left behind', !(int)$conn->query("SELECT COUNT(*) FROM news_stories WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn());
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
