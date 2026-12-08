<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A run's failed items (Job-Logs-Design, Stage 1): the Intune software sync said "82 failed"
 * and nothing said why. The reasons were in intune_app_sync_job_assets.error_message all along.
 *
 *   - intuneAppSyncRunFailures() lists the devices that failed in batches STARTED during the
 *     run, with their reason; never one from a batch before the run began;
 *   - a batch that failed as a whole is one row with the batch's message, not its devices;
 *   - a device whose asset was deleted shows by its number, never hidden;
 *   - the limit cuts the list but 'total' still counts them all;
 *   - jobRunDetails(): null for a job with no reader;
 *   - over HTTP: api/reporting/job_health.php?view=run returns 'details' to an administrator.
 *
 * Everything is ZZ-tagged and removed by id in finally.
 *
 * Run:  FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_SESS_DIR=C:/wamp64/tmp \
 *       php tests/job-run-details.php http://localhost/freeitsm-prtest
 *
 * @wiki Background-Jobs-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/intune.php';
require_once __DIR__ . '/../includes/job_registry.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nA run's failed items\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes runs, batches and assets.\n");
}
$url = isset($argv[1]) ? rtrim($argv[1], '/') : (getenv('FREEITSM_TEST_URL') ?: null);

$made = ['runs' => [], 'jobs' => [], 'assets' => []];
$tag = 'zzjrd' . bin2hex(random_bytes(3));
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessFile = null;

$asset = function (string $name) use ($conn, &$made, $tag): int {
    $conn->prepare("INSERT INTO assets (hostname) VALUES (?)")->execute(["ZZ-JRD-$name-$tag"]);
    return $made['assets'][] = (int)$conn->lastInsertId();
};
// A batch started $minutesAgo, with [asset id => [status, error]] rows.
$batch = function (int $minutesAgo, string $status, array $rows, ?string $message = null) use ($conn, &$made): int {
    $conn->prepare("INSERT INTO intune_app_sync_jobs (started_datetime, status, total, processed, failed, message)
                    VALUES (UTC_TIMESTAMP() - INTERVAL ? MINUTE, ?, ?, 0, 0, ?)")
         ->execute([$minutesAgo, $status, count($rows), $message ?? 'ZZ test']);
    $id = $made['jobs'][] = (int)$conn->lastInsertId();
    foreach ($rows as $assetId => [$st, $err]) {
        $conn->prepare("INSERT INTO intune_app_sync_job_assets (job_id, asset_id, status, error_message) VALUES (?, ?, ?, ?)")
             ->execute([$id, $assetId, $st, $err]);
    }
    return $id;
};

try {
    $a = $asset('A'); $b = $asset('B'); $c = $asset('C'); $gone = $asset('GONE');

    // Before the run: a failure that must NOT be listed.
    $batch(120, 'done', [$c => ['error', 'ZZ old failure']]);

    // The run: started 60 minutes ago, finished now.
    $conn->prepare("INSERT INTO job_runs (job_key, trigger_kind, outcome, started_datetime, finished_datetime)
                    VALUES ('intune_app_sync', 'cron', 'partial', UTC_TIMESTAMP() - INTERVAL 60 MINUTE, UTC_TIMESTAMP())")->execute();
    $runId = $made['runs'][] = (int)$conn->lastInsertId();
    $run = $conn->query("SELECT * FROM job_runs WHERE id = $runId")->fetch(PDO::FETCH_ASSOC);

    $batch(50, 'done', [$a => ['done', null], $b => ['error', 'ZZ HTTP 403: Forbidden'], $gone => ['error', 'ZZ timeout']]);
    $whole = $batch(40, 'error', [$c => ['pending', null]], 'ZZ credentials rejected');
    $conn->prepare("DELETE FROM assets WHERE id = ?")->execute([$gone]);

    $f = intuneAppSyncRunFailures($conn, $run);
    $labels = array_column($f['items'], 'label');
    $byLabel = array_column($f['items'], 'message', 'label');
    ok('two failed devices + one whole-batch row counted', $f['total'] === 3, json_encode($f));
    ok('the failed device is listed with its reason', ($byLabel["ZZ-JRD-B-$tag"] ?? '') === 'ZZ HTTP 403: Forbidden', json_encode($labels));
    ok('a device read without error is not listed', !in_array("ZZ-JRD-A-$tag", $labels, true));
    ok('a failure from a batch before the run is not listed', !in_array('ZZ old failure', $byLabel, true));
    ok('a deleted asset shows by its number', isset($byLabel['#' . $gone]), json_encode($labels));
    ok('a whole-batch failure is one row with the batch message',
       ($byLabel["Batch $whole (1 device(s))"] ?? '') === 'ZZ credentials rejected', json_encode($labels));

    $cut = intuneAppSyncRunFailures($conn, $run, 1);
    ok('the limit cuts the list but total counts all', count($cut['items']) === 1 && $cut['total'] === 3, json_encode($cut));

    $d = jobRunDetails($conn, $run);
    ok('jobRunDetails() runs the registry reader', $d !== null && $d['total'] === 3);
    ok('jobRunDetails() is null for a job without a reader', jobRunDetails($conn, ['job_key' => 'sla_breach'] + $run) === null);

    if ($url) {
        $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
        $sid = 'zzjrd' . bin2hex(random_bytes(6));
        $sessFile = "$sessDir/sess_$sid";
        file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';analyst_name|s:7:"ZZ Test";is_admin|i:1;csrf_token|s:64:"' . bin2hex(random_bytes(32)) . '";');
        $ch = curl_init("$url/api/reporting/job_health.php?view=run&id=$runId");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
        $j = json_decode((string)curl_exec($ch), true) ?: [];
        ok('view=run returns the failed items', ($j['details']['total'] ?? null) === 3, json_encode($j));
    } else {
        echo "  SKIP  HTTP check (pass the install URL as the first argument)\n";
    }
} finally {
    if ($sessFile) @unlink($sessFile);
    foreach ($made['jobs'] as $id) {
        $conn->prepare("DELETE FROM intune_app_sync_job_assets WHERE job_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM intune_app_sync_jobs WHERE id = ?")->execute([$id]);
    }
    foreach ($made['runs'] as $id) $conn->prepare("DELETE FROM job_runs WHERE id = ?")->execute([$id]);
    foreach ($made['assets'] as $id) $conn->prepare("DELETE FROM assets WHERE id = ?")->execute([$id]);
}

echo str_repeat('-', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
