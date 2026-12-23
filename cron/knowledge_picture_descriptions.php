<?php
/**
 * Knowledge picture descriptions (#605 follow-up) - every 30 minutes.
 *
 * Describes the pictures in PUBLIC Knowledge articles that have no description yet, with the
 * optional picture-description model (Knowledge -> Settings -> AI -> Picture descriptions), so
 * the web chat AI can choose a picture by what it shows. Up to PICTURES_PER_RUN per run; a
 * picture is tried at most three times. Nothing to do - and "Not needed" on Background jobs -
 * until a model is set up.
 *
 *   php cron/knowledge_picture_descriptions.php
 *
 * @see includes/knowledge/picture_descriptions.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line.\n");
}
set_time_limit(900);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/job_runs.php';
require_once __DIR__ . '/../includes/module_availability.php';
require_once __DIR__ . '/../includes/knowledge/picture_descriptions.php';

/** Pictures described per run: a few seconds each. */
const PICTURES_PER_RUN = 25;

try {
    $conn = connectToDatabase();
} catch (Throwable $e) {
    fwrite(STDERR, "Database unavailable\n");
    exit(1);
}

$trigger = JobRun::scheduledTrigger();
if (cronModuleSwitchedOff($conn, 'knowledge', 'knowledge_picture_descriptions', $trigger)) exit(0);

if (kbPictureDescriberConfig($conn) === null) {
    JobRun::skipped($conn, 'knowledge_picture_descriptions', $trigger, 'No picture-description model is set up.');
    echo "No picture-description model is set up (Knowledge > Settings > AI). Nothing to do.\n";
    exit(0);
}
if (!JobRun::lock($conn, 'knowledge_picture_descriptions', $trigger)) exit(0);

$runId = JobRun::start($conn, 'knowledge_picture_descriptions', $trigger);
$exit = 0;
try {
    $r = kbDescribePictures($conn, PICTURES_PER_RUN);
    $summary = sprintf('%d pictures described, %d could not be.', $r['described'], $r['failed']);
    // Every picture failing (a wrong key, a model that cannot see) is a failed run, so it
    // shows on Background jobs; some failing among successes is a finished run with the reasons.
    if ($r['failed'] > 0 && $r['described'] === 0) {
        JobRun::fail($conn, $runId, new RuntimeException($summary . ' ' . implode(' | ', $r['errors'])));
        fwrite(STDERR, "Knowledge picture descriptions: $summary\n");
        $exit = 1;
    } else {
        JobRun::finish($conn, $runId, 'ok', ['described' => $r['described'], 'failed' => $r['failed']], $summary);
        echo "Knowledge picture descriptions: $summary\n";
    }
} catch (Throwable $e) {
    JobRun::fail($conn, $runId, $e);
    fwrite(STDERR, 'Knowledge picture descriptions failed: ' . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    JobRun::unlock($conn, 'knowledge_picture_descriptions');
}
exit($exit);
