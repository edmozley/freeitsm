<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 3 - Files (wiki MCP-Expansion-Design): find_file over filesFindByName() -
 * the Files search box's own search (now shared with api/files/search.php): names only, folders
 * the analyst holds View on, audited. Not company_safe.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-file-tools.php
 *
 * ZZ analysts, ZZ folders (one granted, one not, one in the recycle bin) and ZZ file rows (no
 * stored bytes - the search reads names only); all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/files/search.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 900)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMI' . strtoupper(bin2hex(random_bytes(2)));
$made = ['analysts' => [], 'folders' => [], 'tenants' => []];
try {
    $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company A", strtolower("$tag-a")]);
    $A = $made['tenants'][] = (int)$conn->lastInsertId();
    $mk = function (string $who) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 1, 1, 1, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid")]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $reader = $mk('reader');   // an administrator - Files gives admins nothing extra
    $other = $mk('other');
    $folder = function (string $name, ?int $parent = null, bool $deleted = false) use ($conn, &$made): int {
        $conn->prepare("INSERT INTO files_folders (parent_id, name, inherit_permissions, deleted_datetime) VALUES (?, ?, 1, ?)")->execute([$parent, $name, $deleted ? date('Y-m-d H:i:s') : null]);
        return $made['folders'][] = (int)$conn->lastInsertId();
    };
    $grant = fn(int $f, int $a) => $conn->prepare("INSERT INTO files_permissions (folder_id, principal_type, principal_id, level) VALUES (?, 'analyst', ?, 1)")->execute([$f, $a]);
    $file = fn(int $f, string $name, int $size) => $conn->prepare("INSERT INTO files_items (folder_id, name, size_bytes) VALUES (?, ?, ?)")->execute([$f, $name, $size]);

    $infra = $folder("$tag Infrastructure");
    $net = $folder("$tag Network", $infra);
    $grant($infra, $reader);
    $file($net, "$tag-core-diagram.vsdx", 2500000);
    $file($net, "$tag-firewall-backup.cfg", 4000);
    $hr = $folder("$tag HR");
    $grant($hr, $other);
    $file($hr, "$tag-salaries.xlsx", 9000);
    $file($hr, "$tag-network-pay.pdf", 9000);
    $bin = $folder("$tag Old", $infra, true);
    $file($bin, "$tag-binned-diagram.vsdx", 100);

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nfind_file\n";
    $r = mcpToolFindFile($conn, ['name' => "$tag-core"], $reader, $key($reader, null));
    ok('a file by part of its name, with path, size and date', str_contains($r, "- $tag-core-diagram.vsdx - in $tag Infrastructure / $tag Network, 2.4 MB, changed"), $r);
    $r = mcpToolFindFile($conn, ['name' => "$tag*.vsdx"], $reader, $key($reader, null));
    ok('a wildcard', str_contains($r, "$tag-core-diagram.vsdx") && !str_contains($r, "$tag-firewall"), $r);
    ok('not a file in a folder in the recycle bin', !str_contains($r, 'binned'), $r);
    $r = mcpToolFindFile($conn, ['name' => "$tag Network"], $reader, $key($reader, null));
    ok('a folder by name, as its path', str_contains($r, "- $tag Infrastructure / $tag Network"), $r);
    $r = mcpToolFindFile($conn, ['name' => "$tag-sal"], $reader, $key($reader, null));
    ok('not a file in a folder they cannot View - even as an administrator', str_contains($r, 'Nothing in Files that you can see'), $r);
    ok('POSITIVE CONTROL: the person granted it finds it', str_contains(mcpToolFindFile($conn, ['name' => "$tag-sal"], $other, $key($other, null)), "$tag-salaries.xlsx"));
    ok('too short: asks for more', str_contains(mcpToolFindFile($conn, ['name' => 'a'], $reader, $key($reader, null)), 'at least two letters'));
    $aud = $conn->prepare("SELECT COUNT(*) FROM files_audit WHERE analyst_id = ? AND action = 'search'");
    $aud->execute([$reader]);
    ok('every search is audited, as on the screen', (int)$aud->fetchColumn() >= 4);

    echo "\nThe screen's search is the same function\n";
    $f = filesFindByName($conn, $reader, "$tag-core");
    ok('filesFindByName(): the item with its level', count($f['items']) === 1 && $f['items'][0]['level'] === 1, $f);
    ok('api/files/search.php calls it', str_contains((string)file_get_contents('api/files/search.php'), 'filesFindByName('));

    echo "\nWho is offered it - NOT company safe\n";
    $t = mcpTools();
    ok('find_file: Files, not company safe, not sensitive', ($t['find_file']['module'] ?? '') === 'files' && empty($t['find_file']['company_safe']) && empty($t['find_file']['sensitive']));
    ok('offered to a key that sees every company', mcpToolAllowed($conn, $key($reader, null), $t['find_file']));
    ok('NOT offered to a key limited to some companies', !mcpToolAllowed($conn, $key($reader, [$A]), $t['find_file']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (array_reverse($made['folders']) as $id) {
        $conn->prepare('DELETE FROM files_items WHERE folder_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM files_permissions WHERE folder_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM files_folders WHERE id = ?')->execute([$id]);
    }
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM files_audit WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) {} }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
