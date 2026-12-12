<?php
/**
 * Access reviews (Access-Module-Design, stage 2) - the daily run.
 *
 *   php cron/access_reviews.php            (or let cron/run.php start it)
 *   php cron/access_reviews.php --dry-run  (say what would happen, change and send nothing)
 *
 * Starts a review for every service that is due (only when Access -> Settings -> Reviews says
 * reviews start by themselves), finishes items whose removals have since happened, and sends
 * the emails: a review waiting, a reminder before the due date, chasing once overdue, and the
 * reviewer's manager. Stage 4: also access for a limited time - the "ends soon" reminder and, on
 * the day, the removal. All of it is AccessReviewsService::runScheduled().
 *
 * Command line only - no token web address, like cron/run.php: it is started by the built-in
 * scheduler, and sending email to every reviewer is not something to trigger from a URL.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line.\n");
}
set_time_limit(300);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/access_reviews.php';
require_once __DIR__ . '/../includes/job_runs.php';   // run history (#182)
require_once __DIR__ . '/../includes/module_availability.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);
try {
    $conn = connectToDatabase();
} catch (Throwable $e) {
    echo "Database unavailable\n";
    exit(1);
}
$trigger = JobRun::scheduledTrigger();
if (cronModuleSwitchedOff($conn, 'access', 'access_reviews', $trigger)) exit(0);
if (!AccessReviewsService::ready($conn)) {
    JobRun::skipped($conn, 'access_reviews', $trigger, 'Run Database Verification first.');
    echo "Access reviews are not set up yet - run Database Verification.\n";
    exit(0);
}
if ($dryRun) {
    $r = AccessReviewsService::runScheduled($conn, true);
    echo "Dry run: would start {$r['started']} service review(s), end {$r['ended']} access with an end date, and send {$r['sent']} email(s); {$r['no_email']} have nobody to email.\n";
    exit(0);
}
if (!JobRun::lock($conn, 'access_reviews', $trigger)) exit(0);

$runId = JobRun::start($conn, 'access_reviews', $trigger);
try {
    $r = AccessReviewsService::runScheduled($conn, false);
} catch (Throwable $e) {
    JobRun::fail($conn, $runId, $e);
    echo "Access reviews failed: " . $e->getMessage() . "\n";
    exit(1);
}
// A failed send is never silent: the run is partial or failed, shown on Background jobs and
// Watchtower, and every send is in the email log under "Access review".
$status = $r['failed'] === 0 ? 'ok' : ($r['sent'] > 0 ? 'partial' : 'failed');
JobRun::finish($conn, $runId, $status,
    ['started' => $r['started'], 'sent' => $r['sent'], 'failed' => $r['failed'], 'no_email' => $r['no_email'], 'ended' => $r['ended'], 'ending_reminded' => $r['ending_reminded']],
    "Started {$r['started']} service review(s); ended {$r['ended']} access; sent {$r['sent']}, failed {$r['failed']}.");
echo "Started {$r['started']} service review(s); ended {$r['ended']} access with an end date; sent {$r['sent']} email(s), {$r['failed']} failed, {$r['no_email']} with nobody to email.\n";
exit($r['failed'] > 0 && $r['sent'] === 0 ? 1 : 0);
