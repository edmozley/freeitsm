<?php
/**
 * The AI activity log's tidy-up (includes/ai_activity.php) - cron entry point.
 *
 * System -> AI activity keeps one row per AI call for "Keep the log for" (default 365
 * days), and - only while "Keep prompts and responses" is on - their text for its own,
 * shorter period. This removes what is older, empties the text store when that setting
 * is switched off, and removes JSON-line files older than the log.
 *
 * Started by the built-in scheduler (cron/run.php) once a day; nothing to set up.
 *
 * SECURITY (HTTP invocation only), as the other crons: the shared
 * workflow_cron_token as ?token=. CLI invocation skips the token.
 */

set_time_limit(600);
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/encryption.php';   // decryptValue() for the token
require_once __DIR__ . '/../includes/ai_activity.php';
require_once __DIR__ . '/../includes/job_runs.php';     // run history (#182)

$isCli = (PHP_SAPI === 'cli');
$trigger = JobRun::scheduledTrigger();
$runId = null;

try {
    $conn = connectToDatabase();

    if (!$isCli) {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'workflow_cron_token'");
        $st->execute();
        $expected = decryptValue($st->fetchColumn() ?: null);
        if (empty($expected)) {
            http_response_code(503);
            JobRun::refused($conn, 'ai_activity_tidy', 'token not set');
            echo "Cron token not set. Run Database Verification to seed workflow_cron_token.\n";
            exit;
        }
        if (!hash_equals((string)$expected, (string)($_GET['token'] ?? ''))) {
            http_response_code(403);
            JobRun::refused($conn, 'ai_activity_tidy', 'wrong token');
            echo "Forbidden\n";
            exit;
        }
    }

    if (!JobRun::lock($conn, 'ai_activity_tidy', $trigger)) exit;
    $runId = JobRun::start($conn, 'ai_activity_tidy', $trigger);
    $r = aiActivityTidy($conn);
    $summary = ($r['rows'] || $r['texts'] || $r['files'])
        ? "Removed {$r['rows']} old row(s), {$r['texts']} stored prompt(s) and {$r['files']} old file(s)."
        : 'Nothing older than the days kept.';
    JobRun::finish($conn, $runId, null, $r, $summary);
    echo "AI activity tidy: $summary\n";

} catch (Throwable $e) {
    if (isset($conn)) JobRun::fail($conn, $runId, $e);
    if (!$isCli) http_response_code(500);
    echo "AI activity tidy failed: " . $e->getMessage() . "\n";
    error_log('cron/ai_activity_tidy.php: ' . $e->getMessage());
    exit(1);
}
