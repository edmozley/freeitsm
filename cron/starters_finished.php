<?php
/**
 * Starters & leavers - cases with every step finished (discussion #548), every 15 minutes.
 *
 * When the last step of a case is closed on the screen, the case finishes at once
 * (WorkflowEngine::dispatch -> StartersService::stepEvent). This job catches the ways of
 * closing a ticket or task that fire no event - a merge, an import, a status that became
 * a closed one - so the jml.steps_finished trigger still fires, once, and a template with
 * "Mark the case done when every step is finished" still marks its case done.
 * Nothing to do - and "Not needed" on Background jobs - until a template has that tick or
 * a workflow listens for the trigger.
 *
 *   php cron/starters_finished.php
 *
 * @see includes/starters/service.php  sweepFinished(), checkFinished()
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
require_once __DIR__ . '/../workflow/includes/engine.php';
require_once __DIR__ . '/../includes/starters/service.php';

try {
    $conn = connectToDatabase();
} catch (Throwable $e) {
    fwrite(STDERR, "Database unavailable\n");
    exit(1);
}

$trigger = JobRun::scheduledTrigger();
if (cronModuleSwitchedOff($conn, 'starters', 'starters_finished', $trigger)) exit(0);

if (!StartersService::finishedReady($conn)) {
    JobRun::skipped($conn, 'starters_finished', $trigger, 'Run System > Database Verification first.');
    echo "Run System > Database Verification first. Nothing to do.\n";
    exit(0);
}
if (!JobRun::lock($conn, 'starters_finished', $trigger)) exit(0);

$runId = JobRun::start($conn, 'starters_finished', $trigger);
$exit = 0;
try {
    $r = StartersService::sweepFinished($conn);
    $summary = sprintf('%d cases looked at, %d finished, %d marked done.', $r['checked'], $r['finished'], $r['done']);
    JobRun::finish($conn, $runId, 'ok', $r, $summary);
    echo "Starters & leavers finished cases: $summary\n";
} catch (Throwable $e) {
    JobRun::fail($conn, $runId, $e);
    fwrite(STDERR, 'Starters & leavers finished cases: ' . $e->getMessage() . "\n");
    $exit = 1;
}
exit($exit);
