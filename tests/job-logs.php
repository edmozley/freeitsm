<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Job logs (Job-Logs-Design, Stage 2): a file per background job run.
 *
 *   - JobRun writes Started / each source / Finished with no change to the job;
 *   - what is written follows the install's default levels, or a job's own choice,
 *     and FAILURES ARE ALWAYS WRITTEN - even when a saved choice leaves them out;
 *   - Write log files off writes nothing;
 *   - a message is cleaned of anything secret-looking;
 *   - JobLog::path() refuses a job key that could leave the folder;
 *   - read() returns whole lines from a byte offset (Follow live) and never half a line;
 *   - prune() deletes by age, then the oldest until under the size limit;
 *   - over HTTP: view=runs says has_log, view=log returns the lines and the next offset,
 *     view=log_download the file, view=logging the settings; action=logging saves them and
 *     puts failures back if a request leaves them out.
 *
 * The first part writes into a temporary folder (FREEITSM_LOG_DIR for this process only);
 * the HTTP part has to use the install's own folder, and deletes what it made. The
 * settings it changes are put back in finally.
 *
 * Run:  FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_SESS_DIR=C:/wamp64/tmp \
 *       php tests/job-logs.php http://localhost/freeitsm-prtest
 *
 * @wiki Background-Jobs-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/job_runs.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nJob logs\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes runs and settings.\n");
}
$url = isset($argv[1]) ? rtrim($argv[1], '/') : (getenv('FREEITSM_TEST_URL') ?: null);
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$keys = ['job_log_files', 'job_log_output', 'job_log_levels', 'job_log_keep_days', 'job_log_max_mb', 'job_health_config'];
$saved = [];
foreach ($keys as $k) {
    $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $s->execute([$k]);
    $v = $s->fetchColumn();
    $saved[$k] = $v === false ? null : $v;
}
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); }
    else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
    JobLog::reset();
};
$runs = [];
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzjoblogs' . bin2hex(random_bytes(3));
$sessFile = null;
$httpFiles = [];
$lines = function (string $job, int $id): array {
    $p = JobLog::path($job, $id);
    return $p && is_file($p) ? array_map(fn($l) => explode("\t", $l, 3), file($p, FILE_IGNORE_NEW_LINES)) : [];
};
$levelsOf = fn(array $ls) => array_column($ls, 1);

try {
    putenv('FREEITSM_LOG_DIR=' . $tmp);
    foreach (['job_log_files', 'job_log_output', 'job_log_levels', 'job_log_keep_days', 'job_log_max_mb'] as $k) $set($k, null);
    $cfg = $saved['job_health_config'] ? (json_decode($saved['job_health_config'], true) ?: []) : [];
    unset($cfg['sla_breach']['log_levels']);
    $set('job_health_config', json_encode($cfg ?: new stdClass()));

    echo "\nWhat a run writes\n";
    ok('the folder comes from FREEITSM_LOG_DIR', JobLog::dir() === $tmp && JobLog::dirFromServer());
    ok('default levels: failures, warnings, successes, information', JobLog::levels($conn, 'sla_breach') === ['error', 'warning', 'success', 'info']);
    $id = $runs[] = JobRun::start($conn, 'sla_breach', 'manual');
    JobRun::source($conn, $id, 'sla_breach', 'zz:a', 'ZZ source A', true);
    JobRun::source($conn, $id, 'sla_breach', 'zz:b', 'ZZ source B', false, 'Graph said no, password=hunter2');
    JobLog::line($conn, $id, 'detail', 'ZZ a detail line');
    JobRun::finish($conn, $id, null, ['sent' => 1]);
    $l = $lines('sla_breach', $id);
    ok('JobRun writes Started, each source and Finished', $levelsOf($l) === ['info', 'success', 'error', 'warning'], json_encode($l));
    ok('...Finished says the outcome and the counts', str_contains($l[3][2] ?? '', 'partial') && str_contains($l[3][2] ?? '', 'sent 1'), $l[3][2] ?? '');
    ok('a detail line is not written by default', !in_array('ZZ a detail line', array_column($l, 2), true));
    ok('a secret in a message is blanked', str_contains($l[2][2] ?? '', 'password=***') && !str_contains(implode(' ', array_column($l, 2)), 'hunter2'), $l[2][2] ?? '');
    ok('each line is time, level, message', (bool)preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $l[0][0] ?? ''));

    echo "\nA job's own choice, and failures always\n";
    $cfg['sla_breach']['log_levels'] = ['detail'];   // failures left out on purpose
    $set('job_health_config', json_encode($cfg));
    ok('a job\'s own levels replace the default, failures added back', JobLog::levels($conn, 'sla_breach') === ['error', 'detail']);
    $id2 = $runs[] = JobRun::start($conn, 'sla_breach', 'manual');
    JobLog::line($conn, $id2, 'detail', 'ZZ detail');
    JobLog::line($conn, $id2, 'error', 'ZZ failure');
    JobLog::line($conn, $id2, 'warning', 'ZZ warning');
    $l = $lines('sla_breach', $id2);
    ok('...detail and failures written, information and warnings not', array_column($l, 2) === ['ZZ detail', 'ZZ failure'], json_encode($l));
    ok('another job still uses the default', JobLog::levels($conn, 'mailbox_import') === ['error', 'warning', 'success', 'info']);
    $set('job_log_levels', 'success');
    ok('a saved default without failures still logs failures', JobLog::levels($conn, 'mailbox_import') === ['error', 'success']);
    JobRun::finish($conn, $id2, 'ok');

    echo "\nSwitched off\n";
    $set('job_log_files', '0');
    $id3 = $runs[] = JobRun::start($conn, 'sla_breach', 'manual');
    JobLog::line($conn, $id3, 'error', 'ZZ not written');
    JobRun::finish($conn, $id3, 'ok');
    ok('Write log files off: no file', !is_file((string)JobLog::path('sla_breach', $id3)));
    $set('job_log_files', null);
    JobLog::line($conn, null, 'error', 'no run');
    ok('no run id: nothing, no error', true);

    echo "\nThe path\n";
    foreach (['../etc', 'a/b', 'a\\b', '', str_repeat('x', 41)] as $bad) ok("path refuses job key '" . substr($bad, 0, 12) . "'", JobLog::path($bad, 5) === null);
    ok('path refuses run id 0', JobLog::path('sla_breach', 0) === null);
    ok('the folder is protected (deny files written)', is_file($tmp . DIRECTORY_SEPARATOR . '.htaccess') && is_file($tmp . DIRECTORY_SEPARATOR . 'web.config'));

    echo "\nReading from an offset (Follow live)\n";
    $r = JobLog::read('sla_breach', $id);
    ok('read from 0 gives every line', count($r['lines']) === 4 && $r['exists'] && $r['next'] === $r['size']);
    $again = JobLog::read('sla_breach', $id, $r['next']);
    ok('read from the end gives nothing new', $again['lines'] === [] && $again['next'] === $r['next']);
    file_put_contents((string)JobLog::path('sla_breach', $id), "2026-12-08T10:00:00Z\tinfo\tZZ half", FILE_APPEND);
    $half = JobLog::read('sla_breach', $id, $r['next']);
    ok('half a line is not returned until it ends', $half['lines'] === [] && $half['next'] === $r['next']);
    file_put_contents((string)JobLog::path('sla_breach', $id), " done\n", FILE_APPEND);
    $whole = JobLog::read('sla_breach', $id, $r['next']);
    ok('...then it is', count($whole['lines']) === 1 && $whole['lines'][0]['msg'] === 'ZZ half done');
    ok('a run with no file: exists false', JobLog::read('sla_breach', 999999999)['exists'] === false);

    echo "\nRetention\n";
    $dir = dirname((string)JobLog::path('zz_prune', 1, true));
    $mk = function (int $n, int $daysOld, int $bytes) use ($dir) {
        $p = $dir . DIRECTORY_SEPARATOR . $n . '.log';
        file_put_contents($p, str_repeat('x', $bytes));
        touch($p, time() - $daysOld * 86400);
        return $p;
    };
    $old = $mk(1, 40, 10); $new = $mk(2, 1, 10);
    JobLog::prune($conn);
    ok('older than 30 days: deleted', !is_file($old));
    ok('newer: kept', is_file($new));
    $set('job_log_max_mb', '1');
    $a = $mk(3, 3, 700000); $b = $mk(4, 2, 700000);
    JobLog::prune($conn);
    ok('over the size: the oldest goes first', !is_file($a) && is_file($b), json_encode([is_file($a), is_file($b)]));
    $set('job_log_max_mb', null);

    putenv('FREEITSM_LOG_DIR');   // the install's own folder from here: the web server reads that one
    // Back to the defaults for the HTTP part (the checks above left a job's own choice saved).
    unset($cfg['sla_breach']['log_levels']);
    $set('job_health_config', json_encode($cfg ?: new stdClass()));
    $set('job_log_levels', null);

    if ($url) {
        echo "\nOver HTTP\n";
        $hid = $runs[] = JobRun::start($conn, 'sla_breach', 'manual');
        JobRun::source($conn, $hid, 'sla_breach', 'zz:h', 'ZZ http source', false, 'ZZ http failure');
        JobRun::finish($conn, $hid);
        $httpFiles[] = (string)JobLog::path('sla_breach', $hid);
        $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
        $sid = 'zzjlg' . bin2hex(random_bytes(6));
        $csrf = bin2hex(random_bytes(32));
        $sessFile = "$sessDir/sess_$sid";
        file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';analyst_name|s:7:"ZZ Test";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $get = function (string $q, bool $json = true) use ($url, $sid) {
            $ch = curl_init("$url/api/reporting/job_health.php?$q");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
            $body = (string)curl_exec($ch);
            return $json ? (json_decode($body, true) ?: ['raw' => substr($body, 0, 300)]) : $body;
        };
        $post = function (array $body) use ($url, $sid, $csrf) {
            $ch = curl_init("$url/api/reporting/job_health.php");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60,
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
            return json_decode((string)curl_exec($ch), true) ?: [];
        };
        $runsList = $get('view=runs&job=sla_breach&limit=5');
        $row = array_values(array_filter($runsList['runs'] ?? [], fn($x) => (int)$x['id'] === $hid))[0] ?? null;
        ok('view=runs: has_log on the run', ($row['has_log'] ?? null) === true, json_encode($row));
        $lg = $get("view=log&id=$hid");
        ok('view=log: the lines, the next offset', count($lg['lines'] ?? []) === 3 && ($lg['next'] ?? 0) > 0 && ($lg['run']['job_key'] ?? '') === 'sla_breach', json_encode($lg));
        $more = $get("view=log&id=$hid&from=" . (int)($lg['next'] ?? 0));
        ok('view=log from the end: nothing new', ($more['lines'] ?? null) === []);
        $dl = $get("view=log_download&id=$hid", false);
        ok('view=log_download: the file', str_contains($dl, 'ZZ http failure'));
        $ls = $get('view=logging');
        ok('view=logging: settings and the folder (administrator)', isset($ls['levels'], $ls['keep_days']) && !empty($ls['dir']), json_encode($ls));
        $sv = $post(['action' => 'logging', 'levels' => ['info'], 'files' => true, 'output' => false, 'keep_days' => 14, 'max_mb' => 200]);
        JobLog::reset();
        ok('action=logging saves, failures put back', ($sv['success'] ?? false) && JobLog::settings($conn)['levels'] === ['error', 'info'] && JobLog::settings($conn)['keep_days'] === 14, json_encode($sv));
        $bad = $post(['action' => 'logging', 'levels' => [], 'files' => true, 'keep_days' => 0, 'max_mb' => 200]);
        ok('...0 days refused', ($bad['success'] ?? true) === false);
    } else {
        echo "  SKIP  HTTP checks (pass the install URL as the first argument)\n";
    }
} finally {
    putenv('FREEITSM_LOG_DIR');
    if ($sessFile) @unlink($sessFile);
    foreach ($keys as $k) $set($k, $saved[$k]);
    foreach ($runs as $id) if ($id) {
        $conn->prepare("DELETE FROM job_run_sources WHERE run_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM job_runs WHERE id = ?")->execute([$id]);
    }
    foreach ($httpFiles as $f) @unlink($f);
    if (is_dir($tmp)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($tmp);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
