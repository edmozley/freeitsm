<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * scripts/backup_manifest.php - what to back up on this install, for any backup tool
 * (wiki Backup-And-Restore). Every upload store, Docker's volume folders, the encryption
 * key and the configuration files are listed; nothing secret ever is; --paths leaves out a
 * folder another listed folder covers; it is not reachable over the web.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/backup-manifest.php
 *
 * Switches Files to a ZZ S3 setting for one check and puts every Files storage setting back.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/file_stores.php';
require_once 'includes/storage_persistence.php';
require_once 'includes/encryption.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$run = function (string ...$args): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../scripts/backup_manifest.php');
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
    exec($cmd . ' 2>&1', $lines, $code);
    return ['out' => implode("\n", $lines), 'code' => $code];
};
$norm = fn(string $p) => rtrim(str_replace('\\', '/', $p), '/');
$secretsIn = function (string $out): array {
    $found = [];
    if (defined('DB_PASSWORD') && DB_PASSWORD !== '' && str_contains($out, DB_PASSWORD)) $found[] = 'DB_PASSWORD';
    if (defined('DB_USERNAME') && DB_USERNAME !== '' && preg_match('/\b' . preg_quote(DB_USERNAME, '/') . '\b/', $out) && DB_USERNAME !== 'root') $found[] = 'DB_USERNAME';
    $key = @file_get_contents((string)ENCRYPTION_KEY_PATH);
    if ($key && str_contains($out, trim($key))) $found[] = 'the encryption key itself';
    return $found;
};

echo "\nThe readable list\n";
$t = $run();
ok('runs and exits 0', $t['code'] === 0, $t['out']);
ok('names the database, the folders, the key and the configuration', str_contains($t['out'], '1. The database') && str_contains($t['out'], '3. The encryption key') && str_contains($t['out'], '4. The configuration files'));
ok('says how to restore and to test a restore', str_contains($t['out'], 'db_verify_cli.php --apply') && str_contains($t['out'], 'Test a restore'));
ok('no password, user name or key in it', !$secretsIn($t['out']), $secretsIn($t['out']));

echo "\n--json\n";
$j = $run('--json');
$m = json_decode($j['out'], true);
ok('valid JSON, format freeitsm-backup-manifest v1', is_array($m) && ($m['format'] ?? '') === 'freeitsm-backup-manifest' && ($m['version'] ?? 0) === 1, substr($j['out'], 0, 200));
$paths = array_column($m['folders'] ?? [], 'path');
$missing = array_filter(array_keys(FILE_STORES), fn($k) => !in_array($norm(fileStoreDir($k)), $paths, true));
ok('every upload store is listed (FILE_STORES)', !$missing, $missing);
$missingVol = array_filter(storagePersistenceDirectories(), fn($d) => empty($d['critical']) && !in_array($norm((string)$d['path']), $paths, true));
ok("every folder Docker keeps on a volume is listed", !$missingVol, array_column($missingVol, 'rel'));
ok('the encryption key is the configured one', ($m['encryption_key']['path'] ?? '') === $norm((string)ENCRYPTION_KEY_PATH), $m['encryption_key'] ?? null);
ok('config.php is listed', (bool)array_filter($m['config_files'] ?? [], fn($f) => str_ends_with($f, '/config.php')), $m['config_files'] ?? null);
ok('the database: name, no password field at all', ($m['database']['name'] ?? null) === DB_NAME && !array_key_exists('password', $m['database'] ?? []) && !array_key_exists('username', $m['database'] ?? []));
ok('no secret anywhere in the JSON', !$secretsIn($j['out']), $secretsIn($j['out']));

echo "\n--paths\n";
$p = $run('--paths');
$lines = array_values(array_filter(explode("\n", $p['out'])));
ok('one path per line', $p['code'] === 0 && count($lines) >= 5 && !array_filter($lines, fn($l) => str_contains($l, ' ') && !is_dir($l) && !is_file($l)), $lines);
$nested = [];
foreach ($lines as $a) foreach ($lines as $b) if ($a !== $b && str_starts_with($a, $b . '/')) $nested[] = $a;
ok('no path inside another listed path', !$nested, $nested);
ok('the key file is in it', in_array($norm((string)ENCRYPTION_KEY_PATH), $lines, true));
$uncovered = array_filter(array_keys(FILE_STORES), function ($k) use ($lines, $norm) {
    $d = $norm(fileStoreDir($k));
    foreach ($lines as $l) if ($d === $l || str_starts_with($d, $l . '/')) return false;
    return true;
});
ok('every store is covered by a listed path', !$uncovered, $uncovered);

echo "\nFiles in an S3 bucket\n";
$keys = ['files_storage_driver', 'files_s3_endpoint', 'files_s3_bucket', 'files_s3_access_key_id', 'files_s3_secret', 'files_s3_prefix'];
$saved = [];
$st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
foreach ($keys as $k) { $st->execute([$k]); $v = $st->fetchColumn(); $saved[$k] = $v === false ? null : $v; }
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
try {
    $secret = 'ZZSECRET' . bin2hex(random_bytes(8));
    $set('files_storage_driver', 's3');
    $set('files_s3_endpoint', 'https://zz-s3.example.invalid');
    $set('files_s3_bucket', 'zz-manifest-bucket');
    $set('files_s3_access_key_id', 'ZZACCESSKEYID123');
    $set('files_s3_secret', encryptValue($secret));
    $set('files_s3_prefix', 'zz/');
    $s = $run('--json');
    $ms = json_decode($s['out'], true);
    ok('says Files is in a bucket, and which', ($ms['files']['storage'] ?? '') === 's3' && ($ms['files']['bucket'] ?? '') === 'zz-manifest-bucket', $ms['files'] ?? null);
    ok('warns that a server backup does not include it', (bool)array_filter($ms['warnings'] ?? [], fn($w) => str_contains($w, 'zz-manifest-bucket') && str_contains($w, 'does not include it')));
    ok('never the secret or the access key', !str_contains($s['out'], $secret) && !str_contains($s['out'], 'ZZACCESSKEYID123'));
    ok('no Files folder listed for a bucket', !in_array('files', array_column($ms['folders'] ?? [], 'store'), true));
} finally {
    foreach ($saved as $k => $v) $set($k, $v);
}

echo "\nUsage and the web\n";
ok('an unknown flag is a usage error (exit 2)', $run('--nonsense')['code'] === 2);
if ($url !== '') {
    $ch = curl_init("$url/scripts/backup_manifest.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    ok('not reachable over the web', in_array($code, [403, 404], true) && !str_contains($body, 'freeitsm-backup-manifest'), $code);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
