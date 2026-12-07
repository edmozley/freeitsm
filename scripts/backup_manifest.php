<?php
/* 🔴 COMMAND LINE ONLY - see scripts/.htaccess. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * What to back up on THIS install - for any backup tool (wiki Backup-And-Restore).
 *
 *   php scripts/backup_manifest.php            readable, with the warnings
 *   php scripts/backup_manifest.php --json     for programs (format "freeitsm-backup-manifest" v1)
 *   php scripts/backup_manifest.php --paths    one path per line: restic --files-from, rsync --files-from, tar -T
 *
 * FreeITSM does not make backups (decided 7 December 2026, wiki Backup-Companion-Tools):
 * whoever runs the server does, with a proper backup tool. This only TELLS that tool
 * what matters here, read from the same places FreeITSM itself reads, so it stays right
 * when a folder is added or moved:
 *   - the database (name, server; NEVER a password),
 *   - every upload store (FILE_STORES / fileStoreDir()) and where Files keeps its content,
 *   - the encryption key file (without it, encrypted settings can never be read again),
 *   - the configuration files (they hold the database password - keep backups encrypted).
 *
 * Read-only: it copies, writes and changes nothing. Exits 0, or 1 when the database could
 * not be reached (the list is still printed, with that said).
 *
 * TRAP: never print a password or secret here - a manifest is pasted into tickets, runbooks
 * and chat. tests/backup-manifest.php checks.
 */

chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/version.php';
require_once 'includes/file_stores.php';
require_once 'includes/encryption.php';   // defines ENCRYPTION_KEY_PATH when config.php did not

const BACKUP_MANIFEST_FORMAT = 'freeitsm-backup-manifest';
const BACKUP_MANIFEST_VERSION = 1;

$mode = in_array('--json', $argv, true) ? 'json' : (in_array('--paths', $argv, true) ? 'paths' : 'text');
if (array_diff(array_slice($argv, 1), ['--json', '--paths'])) {
    fwrite(STDERR, "usage: php scripts/backup_manifest.php [--json | --paths]\n");
    exit(2);
}

$norm = fn(string $p) => rtrim(str_replace('\\', '/', $p), '/');
$appRoot = $norm(realpath('.') ?: getcwd());
$warnings = [];

// ---- the database ------------------------------------------------------------------
$db = ['name' => defined('DB_NAME') ? DB_NAME : null, 'server' => defined('DB_SERVER') ? DB_SERVER : null, 'version' => null,
       'consistent_dump' => defined('DB_NAME') ? 'mysqldump --single-transaction --routines --triggers ' . DB_NAME : null];
$conn = null;
try {
    $conn = connectToDatabase();
    $db['version'] = (string)$conn->query('SELECT VERSION()')->fetchColumn();
} catch (Throwable $e) {
    $warnings[] = 'The database could not be reached, so where Files keeps its content is unknown - run this again when it is up.';
}

// ---- folders -----------------------------------------------------------------------
$folders = [];
foreach (FILE_STORES as $key => $store) {
    $dir = $norm(fileStoreDir($key));
    $folders[] = ['store' => $key, 'path' => $dir, 'exists' => is_dir($dir)];
}

// Also the folders Docker keeps on volumes (storagePersistenceDirectories() - the whole of
// uploads/ among them), so a folder added without being registered as a store is still caught.
require_once 'includes/storage_persistence.php';
foreach (storagePersistenceDirectories() as $d) {
    if (!empty($d['critical'])) continue;   // the key's folder: listed as the key, below
    $dir = $norm((string)$d['path']);
    if (!in_array($dir, array_column($folders, 'path'), true)) $folders[] = ['store' => 'folder:' . $d['rel'], 'path' => $dir, 'exists' => is_dir($dir)];
}

/** Paths with any inside another listed path left out - the outer one covers it. */
$collapse = function (array $paths): array {
    sort($paths);
    $out = [];
    foreach ($paths as $p) {
        foreach ($out as $kept) if ($p === $kept || str_starts_with($p, $kept . '/')) continue 2;
        $out[] = $p;
    }
    return $out;
};

// Files keeps its content where Files -> Settings -> Storage says: a folder, or an S3 bucket.
$files = ['storage' => 'unknown'];
if ($conn) {
    try {
        require_once 'includes/files/storage.php';
        $cfg = filesStorageConfig($conn);
        if (($cfg['driver'] ?? '') === 's3') {
            // Never the keys: where it is, so the bucket's own backup can be checked.
            $files = ['storage' => 's3', 'endpoint' => (string)$cfg['endpoint'], 'bucket' => (string)$cfg['bucket'], 'prefix' => (string)$cfg['prefix']];
            $warnings[] = 'Files keeps its content in an S3 bucket (' . $cfg['bucket'] . '). A file-level backup of this server does not include it: '
                        . 'back the bucket up with your storage provider\'s own tools (versioning, replication or a backup service).';
        } else {
            $root = $norm((string)$cfg['root']);
            $files = ['storage' => 'folder', 'path' => $root, 'exists' => is_dir($root)];
            $folders[] = ['store' => 'files', 'path' => $root, 'exists' => is_dir($root)];
        }
    } catch (Throwable $e) {
        $warnings[] = 'Where Files keeps its content could not be read: ' . $e->getMessage();
    }
}

// ---- the encryption key --------------------------------------------------------------
$keyPath = $norm((string)ENCRYPTION_KEY_PATH);
$key = ['path' => $keyPath, 'exists' => is_file($keyPath),
        'note' => 'Mailbox passwords, integration keys and other saved secrets are encrypted with this key. A backup without it restores them as unreadable, for good.'];
if (!$key['exists']) $warnings[] = 'The encryption key was not found at ' . $keyPath . ' - this install may not have created one yet.';

// ---- configuration files -------------------------------------------------------------
// config.php and the database settings file it loads (db_config.php, wherever config.php
// points). They hold the database password: the backup that holds them must be encrypted.
$configs = [];
foreach (get_included_files() as $f) {
    $f = $norm($f);
    if (basename($f) === 'config.php' && dirname($f) === $appRoot) $configs[] = $f;
    elseif (basename($f) === 'db_config.php') $configs[] = $f;
}
$configs = array_values(array_unique($configs));

// ---- out -----------------------------------------------------------------------------
$manifest = [
    'format'   => BACKUP_MANIFEST_FORMAT,
    'version'  => BACKUP_MANIFEST_VERSION,
    'freeitsm' => FREEITSM_VERSION,
    'app_root' => $appRoot,
    'database' => $db,
    'folders'  => $folders,
    'files'    => $files,
    'encryption_key' => $key,
    'config_files'   => $configs,
    'warnings' => $warnings,
    'restore'  => ['Stop the web server (or the container).', 'Restore the database, the folders, the configuration files and the encryption key.',
                   'Run Database Verification: php scripts/db_verify_cli.php --apply', 'Start the web server, sign in and check a ticket with an attachment.'],
];

if ($mode === 'json') {
    echo json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} elseif ($mode === 'paths') {
    // Every path a file-level tool should include, a folder inside another listed folder
    // left out (the outer one covers it). Folders not created yet are listed too: a store
    // made after this ran is still caught.
    echo implode("\n", $collapse(array_merge(array_column($folders, 'path'), [$keyPath], $configs))), "\n";
} else {
    $line = fn(string $s = '') => print($s . "\n");
    $line('FreeITSM ' . FREEITSM_VERSION . ' - what to back up on this install');
    $line(str_repeat('=', 60));
    $line();
    $line('1. The database');
    $line('   ' . ($db['name'] ?? '?') . ' on ' . ($db['server'] ?? '?') . ($db['version'] ? ' (' . $db['version'] . ')' : ''));
    $line('   A consistent copy while FreeITSM runs:  ' . ($db['consistent_dump'] ?? 'mysqldump --single-transaction <database>'));
    $line();
    $line('2. The folders that hold uploaded files');
    $exists = array_column($folders, 'exists', 'path');
    foreach ($collapse(array_column($folders, 'path')) as $f) $line('   ' . $f . (!empty($exists[$f]) ? '' : '   (not created yet - include it anyway)'));
    if (($files['storage'] ?? '') === 's3') $line('   Files: S3 bucket ' . $files['bucket'] . ' - NOT on this server, see below');
    $line();
    $line('3. The encryption key   <- the one people forget');
    $line('   ' . $keyPath . ($key['exists'] ? '' : '   (NOT FOUND)'));
    $line('   ' . $key['note']);
    $line();
    $line('4. The configuration files (they hold the database password - keep the backup encrypted)');
    foreach ($configs as $c) $line('   ' . $c);
    $line();
    if ($warnings) {
        $line('Warnings');
        foreach ($warnings as $w) $line('   ! ' . $w);
        $line();
    }
    $line('To restore: stop the web server, put all four back, run');
    $line('   php scripts/db_verify_cli.php --apply');
    $line('then start it again. Test a restore now and then - a backup never restored is a hope, not a backup.');
    $line();
    $line('For a backup tool:  --paths (one path per line)  or  --json');
}
exit($conn ? 0 : 1);
