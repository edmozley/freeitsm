<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The application Docker stacks default to MySQL 8.4 LTS (GH #676), without
 * dropping the persistent data volume or mistaking initdb for an upgrade.
 *
 *   php tests/docker-mysql-image.php
 *
 * The Zabbix stack has its own database and is deliberately not part of this
 * change. Reads files only: no database, no web server, no Docker.
 */

$root = str_replace('\\', '/', dirname(__DIR__));
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else     { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "  - $detail" : '') . "\n"; }
}

/** Return one two-space-indented service body, stopping at the next service/top-level key. */
function composeServiceBlock(string $root, string $relative, string $service): string {
    $lines = explode("\n", str_replace("\r", '', (string)file_get_contents($root . '/' . $relative)));
    $start = null;
    foreach ($lines as $i => $line) {
        if ($line === '  ' . $service . ':') { $start = $i; break; }
    }
    if ($start === null) return '';
    $block = [];
    for ($i = $start + 1, $n = count($lines); $i < $n; $i++) {
        $line = $lines[$i];
        if (preg_match('/^\S/', $line) || preg_match('/^  [A-Za-z0-9_-]+:\s*$/', $line)) break;
        $block[] = $line;
    }
    return implode("\n", $block);
}

function composeImage(string $block): ?string {
    if (!preg_match('/^    image:\s*(.+?)\s*$/m', $block, $m)) return null;
    $value = preg_replace('/\s+#.*$/', '', trim($m[1]));
    return trim((string)$value, "\"'");
}

echo "Application Docker stacks use MySQL 8.4 LTS\n";
echo str_repeat('=', 72) . "\n";

$rootDb = composeServiceBlock($root, 'docker-compose.yml', 'db');
$proxyDb = composeServiceBlock($root, 'docker/proxy-test/docker-compose.yml', 'db');
$zabbixDb = composeServiceBlock($root, 'tests/zabbix/docker-compose.yml', 'zbx-db');
check('the root db service is found', $rootDb !== '');
check('the root db image is mysql:8.4', composeImage($rootDb) === 'mysql:8.4', (string)composeImage($rootDb));
check('the root db keeps its data volume and schema seed',
    str_contains($rootDb, 'db-data:/var/lib/mysql')
    && str_contains($rootDb, './database/freeitsm.sql:/docker-entrypoint-initdb.d/01-schema.sql'));

check('the proxy-test db service is found', $proxyDb !== '');
check('the proxy-test db image is mysql:8.4', composeImage($proxyDb) === 'mysql:8.4', (string)composeImage($proxyDb));
check('the proxy-test db keeps its data volume and schema seed',
    str_contains($proxyDb, 'db-data:/var/lib/mysql')
    && str_contains($proxyDb, '../../database/freeitsm.sql:/docker-entrypoint-initdb.d/01-schema.sql'));

check('the Zabbix-owned database is outside this change', composeImage($zabbixDb) === 'mysql:8.0', (string)composeImage($zabbixDb));

$proxyReadme = (string)file_get_contents($root . '/docker/proxy-test/README.md');
check('the proxy-test README names MySQL 8.4', str_contains($proxyReadme, 'MySQL 8.4'));

$readme = (string)file_get_contents($root . '/README.md');
$heading = '### Moving an existing Docker install to MySQL 8.4';
$headingAt = strpos($readme, $heading);
$upgrade = $headingAt === false ? '' : substr($readme, $headingAt);
check('the README has existing-deployment upgrade guidance', $headingAt !== false);
check('the guidance uses the real backup manifest and backup guide',
    str_contains($upgrade, 'docker compose exec -w /var/www/html app php scripts/backup_manifest.php')
    && str_contains($upgrade, 'https://github.com/edmozley/freeitsm/wiki/Backup-And-Restore'));
$oracleLinks = [
    'https://dev.mysql.com/doc/refman/8.4/en/upgrade-paths.html',
    'https://dev.mysql.com/doc/refman/8.4/en/upgrade-prerequisites.html',
    'https://dev.mysql.com/doc/refman/8.4/en/docker-mysql-getting-started.html#docker-upgrading',
];
foreach ($oracleLinks as $link) check("the guidance links Oracle: $link", str_contains($upgrade, $link));
check('the guidance warns about mysql_native_password in 8.4',
    str_contains($upgrade, 'mysql_native_password')
    && str_contains($upgrade, 'https://dev.mysql.com/doc/refman/8.4/en/native-pluggable-authentication.html'));
check('the guidance says initdb is not an existing-volume upgrade',
    str_contains($upgrade, 'docker-entrypoint-initdb.d') && str_contains($upgrade, 'empty data directory'));
check('the guidance includes the FreeITSM post-upgrade checks',
    str_contains($upgrade, 'System → Database Verification') && str_contains($upgrade, 'D019 Page health'));

echo str_repeat('-', 72) . "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
