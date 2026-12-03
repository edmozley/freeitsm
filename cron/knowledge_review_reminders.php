<?php
/**
 * Knowledge review reminders (GH #469) - once a day.
 *
 * Tells each article owner, in one bell notification, how many of their articles are due or
 * overdue for review; articles with no owner go to the person chosen in Knowledge -> Settings ->
 * Reviews. Off until a Knowledge administrator turns it on there. Daily or weekly is decided by
 * that setting, not by how often this runs: a second run in the same day (or week) sends nothing.
 *
 *   php cron/knowledge_review_reminders.php
 *
 * @see includes/knowledge/review_reminders.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line.\n");
}
set_time_limit(300);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/job_runs.php';
require_once __DIR__ . '/../includes/module_availability.php';
require_once __DIR__ . '/../includes/knowledge/review_reminders.php';

try {
    $conn = connectToDatabase();
} catch (Throwable $e) {
    fwrite(STDERR, "Database unavailable\n");
    exit(1);
}

$trigger = JobRun::scheduledTrigger();
if (cronModuleSwitchedOff($conn, 'knowledge', 'knowledge_review_reminders', $trigger)) exit(0);

if (knowledgeReviewReminderSettings($conn)['mode'] === 'off') {
    JobRun::skipped($conn, 'knowledge_review_reminders', $trigger, 'Review reminders are switched off.');
    echo "Review reminders are switched off (Knowledge > Settings > Reviews). Nothing to do.\n";
    exit(0);
}
if (!JobRun::lock($conn, 'knowledge_review_reminders', $trigger)) exit(0);

$runId = JobRun::start($conn, 'knowledge_review_reminders', $trigger);
try {
    $r = knowledgeReviewRemindersRun($conn);
    $summary = sprintf('%d people told about %d articles due for review%s.', $r['notified'], $r['articles'],
                       $r['unowned'] ? ' (' . $r['unowned'] . ' with no owner)' : '');
    JobRun::finish($conn, $runId, 'ok', $r, $summary);
    echo "Knowledge review reminders: $summary\n";
} catch (Throwable $e) {
    JobRun::fail($conn, $runId, $e);
    fwrite(STDERR, 'Knowledge review reminders failed: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    JobRun::unlock($conn, 'knowledge_review_reminders');
}
exit(0);
