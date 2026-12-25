<?php
/**
 * Major incidents - the signals that suggest one (wiki Major-Incidents-Design, stage 6). Every few minutes.
 *
 * A Service Status incident with a service at the worst impact level, or many open tickets about
 * one CMDB object in a short time (Major incidents -> Settings -> General -> Signals), SUGGESTS a
 * major incident: the bell for everyone allowed to declare, a banner on the ticket, a card on the
 * Dashboard. A person declares or dismisses it. A signal set to "declare by itself" declares one
 * with the manager chosen there. Each thing is suggested once.
 *
 *   php cron/major_incident_signals.php
 *
 * @see MajorIncidentsService::scanSignals()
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
if (cronModuleSwitchedOff($conn, 'major-incidents', 'major_incident_signals', $trigger)) exit(0);
if (!JobRun::lock($conn, 'major_incident_signals', $trigger)) exit(0);

$runId = JobRun::start($conn, 'major_incident_signals', $trigger);
try {
    $r = MajorIncidentsService::scanSignals($conn);
    $summary = sprintf('%d suggested, %d declared by a signal.', $r['suggested'], $r['declared']);
    JobRun::finish($conn, $runId, 'ok', $r, $summary);
    echo "Major incident signals: $summary\n";
} catch (Throwable $e) {
    JobRun::fail($conn, $runId, $e);
    fwrite(STDERR, 'Major incident signals failed: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    JobRun::unlock($conn, 'major_incident_signals');
}
exit(0);
