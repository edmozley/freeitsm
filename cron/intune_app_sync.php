<?php
/**
 * Intune software sync - scheduled entry point (CLI only).
 *
 *   php cron/intune_app_sync.php
 *
 * The same sync as Sync software on System -> Integrations -> Microsoft 365 -> Intune -> Import: the apps
 * installed on each Intune device, into the software inventory. The button runs
 * ONE batch (the batch size on that tab) and expects somebody to keep pressing
 * it; this runs batch after batch until every eligible device has been read once
 * - the ones tried longest ago first - or until it has run for
 * INTUNE_APP_SYNC_BUDGET seconds, when the next run carries on where it stopped.
 * The work, and how its outcome is decided, is intuneScheduledAppSync().
 *
 * Devices whose software the agent already reports are skipped, as the button
 * skips them (intuneGetAppSyncCandidates()). Never two at once: its run lock,
 * and a batch already running from the settings tab is left to finish (the run
 * is then recorded as skipped).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line.\n");
}
set_time_limit(0);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/intune.php';
require_once __DIR__ . '/../includes/job_runs.php';   // run history (#182)
require_once __DIR__ . '/../includes/job_registry.php'; // jobRunDetails() - the failed devices

/** Seconds one run may spend starting batches; a batch already started finishes. */
const INTUNE_APP_SYNC_BUDGET = 45 * 60;
/** Most failed devices printed to stderr per run; the rest are counted. */
const INTUNE_APP_SYNC_STDERR_LINES = 50;

$conn = connectToDatabase();
$trigger = JobRun::scheduledTrigger();
if (cronModuleSwitchedOff($conn, 'assets', 'intune_app_sync', $trigger)) exit(0);
if (intuneGetSettings($conn) === null) {
    JobRun::skipped($conn, 'intune_app_sync', $trigger, 'Intune is not set up: no tenant, client id or secret.');
    exit(0);
}
if (!JobRun::lock($conn, 'intune_app_sync', $trigger)) exit(0);
$runId = JobRun::start($conn, 'intune_app_sync', $trigger);

$r = intuneScheduledAppSync($conn, INTUNE_APP_SYNC_BUDGET);
if ($r['outcome'] !== 'skipped') {
    JobRun::source($conn, $runId, 'intune_app_sync', 'part:software', 'Software', $r['outcome'] !== 'failed', $r['summary']);
}
echo date('c') . ' ' . $r['outcome'] . ' - ' . $r['summary'] . "\n";
// Why each device failed, on stderr - `docker logs` and a cron's mail show it, where people look
// first (Job-Logs-Design, Stage 1). At most INTUNE_APP_SYNC_STDERR_LINES; the run's window has them all.
if (!empty($r['counts']['failed'])) {
    $row = $conn->prepare("SELECT job_key, started_datetime, finished_datetime FROM job_runs WHERE id = ?");
    $row->execute([$runId]);
    $run = $row->fetch(PDO::FETCH_ASSOC);
    $f = $run ? jobRunDetails($conn, $run) : null;
    if ($f && !empty($f['error'])) {
        fwrite(STDERR, "intune_app_sync: the failed devices could not be read - see the PHP error log.\n");
    } elseif ($f) {
        foreach (array_slice($f['items'], 0, INTUNE_APP_SYNC_STDERR_LINES) as $i) {
            fwrite(STDERR, 'intune_app_sync FAIL ' . $i['label'] . ': ' . preg_replace('/\s+/', ' ', $i['message']) . "\n");
        }
        if ($f['total'] > INTUNE_APP_SYNC_STDERR_LINES) {
            fwrite(STDERR, 'intune_app_sync: and ' . ($f['total'] - INTUNE_APP_SYNC_STDERR_LINES)
                         . " more - see Reporting -> Logs -> Background jobs, run #{$runId}.\n");
        }
    }
}
JobRun::finish($conn, $runId, $r['outcome'], $r['counts'], $r['summary']);
exit($r['outcome'] === 'failed' ? 1 : 0);
