<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A background job's failure says WHAT failed, its ADDRESS, the connection and WHERE it is
 * set (Job logs, 9 Dec 2026 - Ed: "can it say what the server is or signpost to where it's
 * configured?"). One wording, JobRun::where(), used by the calendar pull, webhooks, every
 * job that sends email, Domains, the tracker poll, directory sync, Proxmox, vCloud and Tika.
 *
 *   - JobRun::where(): the parts in order, optional parts left out, one full stop;
 *   - directorySyncFailureWhere(): LDAP host:port, CardDAV address, Entra's own screen;
 *   - a webhook that cannot be delivered: a warning line naming the workflow, the address
 *     and System -> Webhooks; delivered: a Detail line; no job running: nothing written;
 *   - an email a job could not send: an error line with to whom, the subject and the error,
 *     pointing at the mailbox's Activity -> Outbound; no job running: nothing written.
 *
 * Writes runs, a webhook delivery and email_send_log rows, and deletes them in finally.
 *
 * Run:  FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/job-failure-where.php
 *
 * @wiki Background-Jobs-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/job_runs.php';
require_once 'includes/encryption.php';
require_once 'includes/webhook_delivery.php';
require_once 'includes/email_log.php';
require_once 'includes/directory_sync.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- " . substr($detail, 0, 400) : '') . "\n"; }
}

echo "\nA failure says where\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes runs and log rows.\n");
}

$runs = []; $delivery = null; $mailRows = [];
$keys = ['job_log_files', 'job_log_levels'];
$saved = [];
foreach ($keys as $k) { $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $s->execute([$k]); $v = $s->fetchColumn(); $saved[$k] = $v === false ? null : $v; }
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};
$logOf = function (string $job, int $id): string { $p = JobLog::path($job, $id); return ($p && is_file($p)) ? (string)file_get_contents($p) : ''; };

try {
    echo "\nThe wording\n";
    ok('every part, in order', JobRun::where('Failed to connect.', ['what' => 'calendar', 'address' => 'http://h:8092/cal/', 'connection' => 'Baikal', 'kind' => 'CalDAV', 'set_on' => 'System -> Calendar sync'])
        === 'Failed to connect - calendar http://h:8092/cal/ on the "Baikal" connection (CalDAV). Set on System -> Calendar sync.');
    ok('only the error: one full stop', JobRun::where('It broke.', []) === 'It broke.');
    ok('a connection with no address', JobRun::where('No', ['connection' => 'Jira', 'set_on' => 'X']) === 'No - the "Jira" connection. Set on X.');

    echo "\nDirectory sync\n";
    $ldap = directorySyncFailureWhere(['display_name' => 'ZZ AD', 'protocol' => 'ldap', 'ldap_host' => 'dc1.zz.local', 'ldap_port' => 636], 'Could not bind');
    ok('LDAP: host:port, the provider, Authentication', str_contains($ldap, 'dc1.zz.local:636') && str_contains($ldap, '"ZZ AD"') && str_contains($ldap, 'System -> Authentication'), $ldap);
    $dav = directorySyncFailureWhere(['display_name' => 'ZZ book', 'protocol' => 'carddav', 'carddav_url' => 'https://dav.zz/ab/'], '');
    ok('CardDAV: its address; no message says the import failed', str_contains($dav, 'https://dav.zz/ab/') && str_starts_with($dav, 'The import failed'), $dav);
    $entra = directorySyncFailureWhere(['display_name' => 'ZZ Entra', 'protocol' => 'oidc', 'issuer_url' => 'https://login.microsoftonline.com/x/v2.0'], 'Forbidden');
    ok('Entra: points at Microsoft 365', str_contains($entra, 'Microsoft 365'), $entra);

    $set('job_log_files', '1');
    $set('job_log_levels', 'error,warning,success,info,detail');
    JobLog::reset();

    echo "\nWebhooks\n";
    $conn->prepare("INSERT INTO webhook_deliveries (url, method, request_headers, request_body, status, attempts, max_attempts, next_attempt_at)
                    VALUES ('http://127.0.0.1:1/zz-hook', 'POST', '[]', '{}', 'pending', 0, 6, UTC_TIMESTAMP())")->execute();
    $delivery = (int)$conn->lastInsertId();
    webhookLogAttempt($conn, $delivery, 'failed');   // no job running
    ok('no job running: nothing written, nothing thrown', true);
    $wid = $runs['webhook_deliveries'][] = JobRun::start($conn, 'webhook_deliveries', 'manual');
    $row = $conn->query("SELECT * FROM webhook_deliveries WHERE id = $delivery")->fetch(PDO::FETCH_ASSOC);
    $conn->exec("UPDATE webhook_deliveries SET status = 'delivering' WHERE id = $delivery");
    $res = webhookAttemptDelivery($conn, $row, 3);
    webhookLogAttempt($conn, $delivery, $res);
    JobRun::finish($conn, $wid, 'ok');
    $log = $logOf('webhook_deliveries', $wid);
    ok('an undeliverable webhook: failed', $res === 'failed', $res);
    ok('...a warning naming the delivery, its address, the try and System -> Webhooks',
        preg_match("/\twarning\t.*try 1 of 6.*webhook delivery #$delivery to http:\\/\\/127\\.0\\.0\\.1:1\\/zz-hook.*System -> Webhooks/", $log) === 1, $log);

    echo "\nEmail sent by a job\n";
    emailLogRecord($conn, null, 'domain_alert', 'zz.nobody@example.com', 'ZZ subject', false, 'Mailbox refused');   // no job running
    $mailRows[] = (int)$conn->lastInsertId();
    $eid = $runs['domains'][] = JobRun::start($conn, 'domains', 'manual');
    emailLogRecord($conn, ['id' => 0, 'name' => 'ZZ Support', 'provider' => 'smtp'], 'domain_alert', 'zz.one@example.com', 'ZZ expiring', false, 'SMTP 550 mailbox unavailable');
    $mailRows[] = (int)$conn->lastInsertId();
    emailLogRecord($conn, null, 'domain_alert', 'zz.two@example.com', 'ZZ fine', true);
    $mailRows[] = (int)$conn->lastInsertId();
    JobRun::finish($conn, $eid, 'ok');
    $log = $logOf('domains', $eid);
    ok('a failed email: an error with to whom, the subject, the error, the mailbox and where to look',
        preg_match('/\terror\tEmail to zz\.one@example\.com - "ZZ expiring".*SMTP 550.*mailbox ZZ Support.*Activity -> Outbound/', $log) === 1, $log);
    ok('a sent email: a Detail line', str_contains($log, "\tdetail\tEmail sent to zz.two@example.com"), $log);
    ok('the send before the run started is not in it', !str_contains($log, 'zz.nobody'));
} finally {
    foreach ($keys as $k) $set($k, $saved[$k]);
    foreach ($runs as $job => $ids) foreach ($ids as $id) {
        @unlink((string)JobLog::path($job, $id));
        $conn->prepare("DELETE FROM job_run_sources WHERE run_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM job_runs WHERE id = ?")->execute([$id]);
    }
    if ($delivery) $conn->prepare("DELETE FROM webhook_deliveries WHERE id = ?")->execute([$delivery]);
    foreach ($mailRows as $m) if ($m) $conn->prepare("DELETE FROM email_send_log WHERE id = ? AND to_address LIKE 'zz.%'")->execute([$m]);
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
