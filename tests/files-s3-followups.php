<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Files in S3: the storage series follow-ups that apply to Files on its own
 * (wiki: Storage-Series-Follow-Ups).
 *   S1  plain http:// to an address on the internet is warned about (never blocked)
 *   S4  a failed Test on Files -> Storage is in the Files audit, never with the secret
 *   N1  every other administrator is told when Files' location changes or a move ends
 *   R1  a stored file that is not the recorded size answers 410 instead of a short or long body
 *   R2  the help says Skip needs s3:ListBucket
 *   R3  the Storage tab's move buttons report errors in the tab, not with alert()
 *
 * Writes (ZZ administrators, settings, notifications, audit rows) happen in one transaction
 * that is rolled back; files go in temporary folders. No S3 server is needed.
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/files-s3-followups.php
 */

$root = dirname(__DIR__);
require_once "$root/config.php";
require_once "$root/includes/functions.php";
require_once "$root/includes/entity_links.php";
require_once "$root/includes/i18n.php";
require_once "$root/includes/services/notifications.php";
require_once "$root/includes/services/files_storage.php";
require_once "$root/includes/files/storage_migration.php";
// Never email anyone (tests/README): storage notifications go to this recorder instead.
require_once "$root/includes/storage/notify.php";
$zzMails = [];
StorageNotify::$mailer = function (string $to, string $subject, string $html) use (&$zzMails): void { $zzMails[] = [$to, $subject]; };

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
function rmTree(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($dir);
}

echo "\nFiles in S3: the storage series follow-ups\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (getenv('FREEITSM_TEST_DATABASE') !== (string)$conn->query('SELECT DATABASE()')->fetchColumn()) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes (rolled back).\n");
}

echo "\nS1: plain http:// to the internet\n";
$warn = fn(string $ep): bool => storageEndpointInsecure($ep);
ok('http:// to a public address is warned about', $warn('http://8.8.8.8:9000') === true);
ok('...not a private (LAN) address', $warn('http://192.168.1.10:9000') === false && $warn('http://10.6.5.13') === false);
ok('...not the server itself, nor a name that is only local', $warn('http://127.0.0.1:9000') === false && $warn('http://localhost:9000') === false
   && $warn('http://minio:9000') === false && $warn('http://nas.local') === false);
ok('...not shared address space (100.64.0.0/10: carrier-grade NAT, Tailscale)', $warn('http://100.64.4.4:9000') === false && $warn('http://100.127.255.1') === false);
ok('...but just outside it is the internet again', $warn('http://100.128.0.1') === true && $warn('http://100.63.255.255') === true);
ok('...not https', $warn('https://8.8.8.8') === false);
ok('...nothing for an empty or broken endpoint', $warn('') === false && $warn('not a url') === false);
$src = (string)file_get_contents("$root/includes/services/files_storage.php");
ok('the Storage tab reports it, and nothing refuses on it (a warning, never a refusal)',
   array_key_exists('insecure', FilesStorageService::describe($conn)['s3'] ?? []) && !preg_match('/storageEndpointInsecure\([^;]*\)\)\s*throw/', $src));

$dir = str_replace('\\', '/', sys_get_temp_dir()) . '/zz-s3fu-' . bin2hex(random_bytes(4));
mkdir($dir);
$conn->beginTransaction();
try {
    foreach (['files_storage_driver', 'files_storage_root', 'files_storage_previous', 'files_max_upload_mb'] as $k) {
        $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    }
    filesStorageReset();
    $tag = 'zzs3fu' . bin2hex(random_bytes(3));
    $mk = function (string $n, int $admin) use ($conn, $tag): int {
        $conn->prepare("INSERT INTO analysts (username, full_name, email, password_hash, is_active, is_admin) VALUES (?, ?, ?, '', 1, ?)")
             ->execute(["$tag$n", "ZZ $tag $n", "$tag$n@example.test", $admin]);
        return (int)$conn->lastInsertId();
    };
    $actor = $mk('actor', 1);
    $other = $mk('other', 1);
    $plain = $mk('plain', 0);

    echo "\nS4: a failed Test is audited\n";
    $secret = 'zz-very-secret-' . bin2hex(random_bytes(4));
    $count = fn() => (int)$conn->query("SELECT COUNT(*) FROM files_audit WHERE action = 'settings' AND detail LIKE '%test_failed%'")->fetchColumn();
    $before = $count();
    $t = FilesStorageService::testAudited($conn, $actor, ['endpoint' => 'http://127.0.0.1:9', 'region' => 'us-east-1', 'bucket' => 'zz-test',
        'access_key_id' => 'zzkey', 'secret' => $secret, 'prefix' => '', 'path_style' => true]);
    ok('CONTROL: the test fails', $t['ok'] === false, json_encode($t));
    ok('the failed Test is in the Files audit', $count() === $before + 1);
    $row = $conn->query("SELECT analyst_id, detail FROM files_audit WHERE action = 'settings' AND detail LIKE '%test_failed%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('...as the person who pressed Test', (int)$row['analyst_id'] === $actor, (string)$row['analyst_id']);
    ok('...with the endpoint, bucket and step', str_contains($row['detail'], '127.0.0.1') && str_contains($row['detail'], 'zz-test') && str_contains($row['detail'], '"step"'), $row['detail']);
    ok('...never the secret', !str_contains($row['detail'], $secret));
    FilesStorageService::testAudited($conn, $actor, ['endpoint' => 'http://zzuser:zz-url-pass@127.0.0.1:9', 'region' => 'us-east-1', 'bucket' => 'zz-test',
        'access_key_id' => 'zzkey', 'secret' => $secret, 'prefix' => '', 'path_style' => true]);
    $row = $conn->query("SELECT detail FROM files_audit WHERE action = 'settings' AND detail LIKE '%test_failed%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('...nor a user name and password pasted into the address', !str_contains($row['detail'], 'zz-url-pass') && !str_contains($row['detail'], 'zzuser')
        && str_contains($row['detail'], '127.0.0.1'), $row['detail']);
    ok('Test answers whether the endpoint is plain http to the internet', array_key_exists('insecure', $t) && $t['insecure'] === false);

    echo "\nN1: administrators are told\n";
    $types = NotificationsService::types();
    ok('a notification type for storage changes, on by default', ($types['storage.changed']['default'] ?? null) === true, json_encode($types['storage.changed'] ?? null));
    ok('...offered on Preferences only to administrators (the only ones sent it)', ($types['storage.changed']['admin_only'] ?? null) === true);
    ok('...linking to Files -> Settings -> Storage', entityLink('files_storage', 1) === 'files/settings/?tab=storage', var_export(entityLink('files_storage', 1), true));
    foreach (['common.notifications.pref.storage.changed', 'common.notifications.event.storage.changed'] as $k) {
        ok("...with a label: $k", t($k) !== $k && t($k) !== '', t($k));
    }
    $bells = function (int $who) use ($conn): int {
        $q = $conn->prepare("SELECT COALESCE(SUM(event_count), 0) FROM notifications WHERE analyst_id = ? AND event_type = 'storage.changed'");
        $q->execute([$who]);
        return (int)$q->fetchColumn();
    };
    $b = $bells($other); $m = count($zzMails);
    FilesStorageService::save($conn, $actor, ['driver' => 'local', 'max_upload_mb' => 100, 'storage_root' => $dir]);
    ok('changing where Files is stored: the other administrators get a bell', $bells($other) === $b + 1, (string)($bells($other) - $b));
    ok('...and an email', count(array_filter(array_slice($zzMails, $m), fn($x) => $x[0] === "{$tag}other@example.test")) === 1);
    ok('...not the one who did it', $bells($actor) === 0);
    ok('...nor someone who is not an administrator', $bells($plain) === 0);
    $b = $bells($other);
    FilesStorageService::save($conn, $actor, ['driver' => 'local', 'max_upload_mb' => 55, 'storage_root' => $dir]);
    ok('changing only the largest upload: nobody is told', $bells($other) === $b);
    $b = $bells($other);
    storageMigrateEnd($conn, 'old_copies_removed', 'zz old place');
    ok('a move ended by the background job is told', $bells($other) === $b + 1);
    $a = $bells($actor);
    storageMigrateEnd($conn, 'finished_kept_old_copies', 'zz old place', $actor);
    ok('...a move ended with Finish is not told to the one who pressed it', $bells($actor) === $a);
    $lastAudit = $conn->query("SELECT analyst_id FROM files_audit WHERE action = 'settings' AND detail LIKE '%finished_kept_old_copies%' ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('...and is audited as them', (int)$lastAudit === $actor, (string)$lastAudit);
    ok('the Files tab passes who pressed Finish', preg_match('/storageMigrateEnd\(\$conn, \'finished_kept_old_copies\', \$m\[\'from_label\'\], \$analystId/', $src) === 1);
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    filesStorageReset();
    rmTree($dir);
}

echo "\nR1: the real size of a stored file\n";
$sdir = str_replace('\\', '/', sys_get_temp_dir()) . '/zz-s3fu-size-' . bin2hex(random_bytes(4));
mkdir($sdir);
filesStorageReset();
FilesStorageCache::$drivers['active'] = new LocalDriver($sdir);
FilesStorageCache::$drivers['previous'] = null;
$key = '2026/12/04/' . bin2hex(random_bytes(16)) . '.bin';
@mkdir(dirname("$sdir/$key"), 0777, true);
file_put_contents("$sdir/$key", 'abcdef');
$serve = function (int $recorded, int $start, int $end) use ($conn, $key): array {
    $began = false;
    ob_start();
    $status = filesServeBytes($conn, ['storage_path' => $key, 'size_bytes' => $recorded], $start, $end, function () use (&$began) { $began = true; });
    return [$status, (string)ob_get_clean(), $began];
};
[$st, $out, $began] = $serve(6, 0, 5);
ok('CONTROL: the right size is sent whole', $st === 0 && $out === 'abcdef' && $began);
[$st, $out, $began] = $serve(10, 0, 9);
ok('recorded bigger than what is stored (truncated): 410, nothing sent, no headers', $st === 410 && $out === '' && !$began, "status $st, '$out'");
[$st, $out, $began] = $serve(4, 0, 3);
ok('recorded smaller (written over): 410 too', $st === 410 && $out === '' && !$began, "status $st");
[$st, $out] = $serve(6, 2, 4);
ok('a range further in is sent as before', $st === 0 && $out === 'cde', "status $st, '$out'");
@unlink("$sdir/$key");
[$st] = $serve(6, 0, 5);
ok('a missing file is still 410', $st === 410, "status $st");
filesStorageReset();
rmTree($sdir);

echo "\nR2 / R3: the Storage tab and its help\n";
// The Settings help section shows paragraphs p1..pN, N from files/help.php.
$shown = preg_match("/'settings'\s*=>\s*(\d+),/", (string)file_get_contents("$root/files/help.php"), $hm) === 1 ? (int)$hm[1] : 0;
$help = '';
for ($i = 1; $i <= $shown; $i++) $help .= ' ' . t("files.help.settings.p$i");
ok('the help page shows that Skip needs s3:ListBucket', str_contains($help, 's3:ListBucket') && str_contains($help, 'Skip'), "paragraphs shown: $shown");
$js = (string)file_get_contents("$root/assets/js/files-settings.js");
$moveJs = substr($js, strpos($js, "\$('stoRetry')"), 2000);
ok('the move buttons never use alert()', !str_contains($moveJs, 'alert('));
ok('...they report into the tab', str_contains($js, "\$('stoMoveMsg')") && str_contains((string)file_get_contents("$root/files/settings/index.php"), 'id="stoMoveMsg"'));
ok('the page loads a script version past 17 (before these changes)', preg_match('/files-settings\.js\?v=(\d+)/', (string)file_get_contents("$root/files/settings/index.php"), $vm) === 1 && (int)$vm[1] > 17, $vm[0] ?? '');

ok('CONTROL: the emails went to the recorder (StorageNotify::$mailer), never out', count($zzMails) > 0, (string)count($zzMails));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
