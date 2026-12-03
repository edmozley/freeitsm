<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #469: review reminders to article owners, against a real database.
 * Run with FREEITSM_TEST_DATABASE=<configured database> php tests/knowledge-review-reminders.php.
 * ZZ fixtures and settings only, inside one transaction that is always rolled back.
 *
 * Checks: off sends nothing; one notification per owner with the right counts (overdue, due
 * within the warning window); archived and undated articles never count; an owner who has
 * left counts as no owner and goes to the chosen recipient; a second run in the same period
 * sends nothing; a new period sends again; the notification names no article.
 */
$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/knowledge/review_reminders.php';
$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }

$pass = 0; $fail = 0;
$check = function (string $label, bool $ok, $detail = '') use (&$pass, &$fail) {
    echo ($ok ? '  PASS ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : '  ' . json_encode($detail)) . "\n";
    $ok ? $pass++ : $fail++;
};
$set = function (string $k, string $v) use ($conn) {
    $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, $v]);
};

$conn->beginTransaction();
try {
    $tag = 'zzrev' . bin2hex(random_bytes(4));
    $analyst = function (string $who, int $active = 1) use ($conn, $tag) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, '!', ?, ?, ?, 0)")
             ->execute([$tag . $who, 'ZZ ' . $who, $tag . $who . '@example.invalid', $active]);
        return (int)$conn->lastInsertId();
    };
    $owner   = $analyst('owner');
    $other   = $analyst('other');
    $leaver  = $analyst('leaver', 0);
    $catcher = $analyst('catcher');
    $article = function (string $title, ?int $ownerId, ?string $review, int $archived = 0) use ($conn, $tag, $owner) {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, owner_id, next_review_date, is_archived, is_published)
                        VALUES (?, '<p>ZZ</p>', ?, ?, ?, ?, 1)")
             ->execute(['ZZ ' . $tag . ' ' . $title, $owner, $ownerId, $review, $archived]);
    };
    $today = '2027-03-10';   // a Wednesday
    $article('overdue',  $owner, '2027-03-01');
    $article('today',    $owner, '2027-03-10');
    $article('soon',     $owner, '2027-03-15');   // within 7 days
    $article('later',    $owner, '2027-04-30');   // outside the window
    $article('archived', $owner, '2027-03-01', 1);
    $article('undated',  $owner, null);
    $article('other',    $other, '2027-03-02');
    $article('leaver',   $leaver, '2027-03-03');
    $article('unowned',  null, '2027-03-04');

    $notes = function (int $id) use ($conn) {
        $st = $conn->prepare("SELECT title, body FROM notifications WHERE analyst_id = ? AND event_type = 'knowledge.review_due'");
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };

    // Off (the default): nothing at all.
    $set('knowledge_review_reminders', 'off');
    $r = knowledgeReviewRemindersRun($conn, $today);
    $check('off: nothing is sent', $r['notified'] === 0 && !$notes($owner));

    // Weekly, 7 days' warning, unowned to the catcher.
    $set('knowledge_review_reminders', 'weekly');
    $set('knowledge_review_warn_days', '7');
    $set('knowledge_review_unowned_to', (string)$catcher);
    $r = knowledgeReviewRemindersRun($conn, $today);
    $mine = $notes($owner);
    $check('the owner gets ONE notification', count($mine) === 1, $mine);
    $check('...counting 3 articles: overdue, due today, due within 7 days (not later, archived or undated)',
        ($mine[0]['title'] ?? '') === '3 Knowledge articles are due for review', $mine[0] ?? null);
    $check('...saying 1 overdue and 2 due within 7 days', str_starts_with((string)($mine[0]['body'] ?? ''), '1 overdue, 2 due within 7 days'), $mine[0] ?? null);
    $check('...and naming no article', strpos((string)($mine[0]['title'] ?? '') . ($mine[0]['body'] ?? ''), $tag) === false);
    $check('another owner is told about their own', count($notes($other)) === 1);
    $check('an owner who has left is not told', count($notes($leaver)) === 0);
    $caught = $notes($catcher);
    $check('the no-owner recipient is told about unowned and left-behind articles', count($caught) === 1
        && preg_match('/(\d+) with no owner/', (string)$caught[0]['body'], $m) && (int)$m[1] >= 2, $caught);

    // The same week again: nothing new.
    $before = (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE event_type = 'knowledge.review_due'")->fetchColumn();
    $r2 = knowledgeReviewRemindersRun($conn, '2027-03-12');
    $after = (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE event_type = 'knowledge.review_due'")->fetchColumn();
    $check('a second run in the same week sends nothing', $r2['notified'] === 0 && $before === $after, [$r2, $before, $after]);

    // Next week: told again (the same bell row, updated - one row per person).
    $r3 = knowledgeReviewRemindersRun($conn, '2027-03-17');
    $check('the next week sends again', $r3['notified'] >= 1 && count($notes($owner)) >= 1, $r3);

    // Daily: a new day is a new period.
    $set('knowledge_review_reminders', 'daily');
    $r4 = knowledgeReviewRemindersRun($conn, '2027-03-18');
    $r5 = knowledgeReviewRemindersRun($conn, '2027-03-18');
    $check('daily: once per day', $r4['notified'] >= 1 && $r5['notified'] === 0, [$r4, $r5]);

    // No recipient chosen: unowned articles reach nobody, owners still hear.
    $set('knowledge_review_unowned_to', '');
    $set('knowledge_review_reminders', 'weekly');
    $r6 = knowledgeReviewRemindersRun($conn, '2027-05-05');
    $check('with nobody chosen, unowned articles are counted but sent to no one', $r6['unowned'] >= 2 && $r6['notified'] >= 1, $r6);

    // A value the page never offers is treated as off.
    $set('knowledge_review_reminders', 'hourly');
    $check('an unknown mode is off', knowledgeReviewReminderSettings($conn)['mode'] === 'off');

    // The job is only "needed" while reminders are on.
    require_once $root . '/includes/job_registry.php';
    $jobs = jobRegistry();
    $check('the job is registered', isset($jobs['knowledge_review_reminders']));
    $set('knowledge_review_reminders', 'off');
    $check('...and not needed while off', !($jobs['knowledge_review_reminders']['needed'])($conn));
    $set('knowledge_review_reminders', 'daily');
    $check('...but needed when on', ($jobs['knowledge_review_reminders']['needed'])($conn));
} catch (Throwable $e) {
    $check('no unexpected exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
