<?php
/**
 * Major incidents - the "update due" bell (wiki Major-Incidents-Design, stage 3). Every few minutes.
 *
 * Each active major incident has an update interval (Major incidents -> Settings -> General, or its
 * own). When the next update is due and nobody has sent one, its manager and the holders of every
 * role marked "Reminded when an update is due" get a bell - once per due time - and the reminder
 * goes on its timeline, so a late update is visible in the review. Nothing is sent to anyone else.
 *
 *   php cron/major_incident_updates.php
 *
 * @see MajorIncidentsService::remindDue()
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line.\n");
}
set_time_limit(120);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/job_runs.php';
require_once __DIR__ . '/../includes/module_availability.php';
require_once __DIR__ . '/../includes/services/major_incidents.php';

try {
    $conn = connectToDatabase();
} catch (Throwable $e) {
    fwrite(STDERR, "Database unavailable\n");
    exit(1);
}

$trigger = JobRun::scheduledTrigger();
if (cronModuleSwitchedOff($conn, 'major-incidents', 'major_incident_updates', $trigger)) exit(0);
if (!JobRun::lock($conn, 'major_incident_updates', $trigger)) exit(0);

$runId = JobRun::start($conn, 'major_incident_updates', $trigger);
try {
    $r = MajorIncidentsService::remindDue($conn);
    $summary = sprintf('%d major incidents with an update due; %d people told.', $r['due'], $r['told']);
    JobRun::finish($conn, $runId, 'ok', $r, $summary);
    echo "Major incident updates: $summary\n";
} catch (Throwable $e) {
    JobRun::fail($conn, $runId, $e);
    fwrite(STDERR, 'Major incident updates failed: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    JobRun::unlock($conn, 'major_incident_updates');
}
exit(0);
