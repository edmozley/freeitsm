<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Read only Network Mapper (discussion #503, stage 1 of Network-Mapper-Viewing-Design).
 *
 *   php tests/network-mapper-read-only.php [base-url]
 *
 * A restricted non-admin is given Network Mapper at the Read only level. They can open a
 * diagram, and every write - create, save, new version, delete, a related article, an icon
 * set, an uploaded picture - is refused in the service, and (with a base URL) over HTTP.
 * The REST node and connector routes, which write with their own SQL, must each ask
 * apiNmRequireWrite(). Both pages mark themselves read only and the list offers no New or
 * Delete. Positive controls: an administrator is full and can create and save.
 *
 * @wiki Network-Mapper-Viewing-Design
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/network_mapper.php';
require_once __DIR__ . '/../includes/services/network_icons.php';

$BASE = isset($argv[1]) ? rtrim($argv[1], '/') . '/' : null;
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
$code = function (callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
};

$conn = connectToDatabase();
$plain = (int)$conn->query("SELECT a.id FROM analysts a WHERE a.is_active = 1 AND a.is_admin = 0 AND a.can_access_all_modules = 0
    AND NOT EXISTS (SELECT 1 FROM analyst_modules m WHERE m.analyst_id = a.id AND m.module_key = 'network-mapper')
    AND NOT EXISTS (SELECT 1 FROM analyst_teams at WHERE at.analyst_id = a.id) ORDER BY a.id LIMIT 1")->fetchColumn();
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$plain || !$admin) { echo "Needs a restricted non-admin with no Network Mapper grant and no team, and an admin.\n"; exit(1); }
$ctxPlain = new ActorContext($plain, null, 'ui', 'en', 'ZZ plain');
$ctxAdmin = new ActorContext($admin, null, 'ui', 'en', 'ZZ admin');
$grant = false; $diagramId = 0;

echo "\nRead only Network Mapper (discussion #503)\n" . str_repeat('=', 70) . "\n";
try {
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, 'network-mapper', 'read')")->execute([$plain]);
    $grant = true;
    ok('Network Mapper offers Read only', in_array('network-mapper', MODULES_WITH_READ_ONLY, true));
    ok('a Read only grant is access', analystCanAccessModule($conn, $plain, 'network-mapper'));
    ok('at the read level', analystModuleLevel($conn, $plain, 'network-mapper') === 'read');
    ok('POSITIVE CONTROL: an administrator is full', analystModuleLevel($conn, $admin, 'network-mapper') === 'full');

    $diagramId = NetworkMapperService::createDiagram($conn, $ctxAdmin, ['title' => 'ZZ-NMRO diagram']);
    ok('POSITIVE CONTROL: an administrator can create a diagram', $diagramId > 0);
    NetworkMapperService::saveDiagram($conn, $ctxAdmin, $diagramId, ['title' => 'ZZ-NMRO diagram', 'nodes' => [], 'connectors' => []]);
    ok('POSITIVE CONTROL: and save it', true);

    ok('they cannot create one', $code(fn() => NetworkMapperService::createDiagram($conn, $ctxPlain, ['title' => 'ZZ-NMRO refused'])) === 'read_only');
    ok('nor save one', $code(fn() => NetworkMapperService::saveDiagram($conn, $ctxPlain, $diagramId, ['title' => 'ZZ-NMRO edited', 'nodes' => [], 'connectors' => []])) === 'read_only');
    ok('nor make a new version', $code(fn() => NetworkMapperService::createVersion($conn, $ctxPlain, $diagramId, ['version_label' => 'v2'])) === 'read_only');
    ok('nor delete one', $code(fn() => NetworkMapperService::deleteDiagram($conn, $ctxPlain, $diagramId)) === 'read_only');
    ok('nor relate an article', $code(fn() => NetworkArticleService::addRelated($conn, $ctxPlain, $diagramId, 1)) === 'read_only');
    ok('nor import an icon set', $code(fn() => NetworkIconService::importStart($conn, $ctxPlain, 'zz-none')) === 'read_only');
    ok('nor upload a picture', $code(fn() => NetworkIconService::addUpload($conn, $ctxPlain, 'x', 'zz.png')) === 'read_only');
    ok('and the diagram is unchanged', (string)$conn->query("SELECT title FROM network_diagrams WHERE id = {$diagramId}")->fetchColumn() === 'ZZ-NMRO diagram');
    ok('a system caller (actor 0) is never read only', $code(fn() => NetworkMapperService::assertCanWrite($conn, new ActorContext(0, null, 'system', 'en', 'system'))) === '');

    // The REST node and connector routes write with their own SQL - each must ask.
    $rest = file_get_contents(__DIR__ . '/../api/v1/resources/network_mapper.php');
    foreach (['apiNmNodesCreate', 'apiNmNodesUpdate', 'apiNmNodesDelete', 'apiNmConnectorsCreate', 'apiNmConnectorsUpdate', 'apiNmConnectorsDelete'] as $fn) {
        $ok = (bool)preg_match('/function ' . $fn . '\([^)]*\): void \{\s*apiNmRequireWrite\(\$conn, \$apiKey\);/', $rest);
        ok("REST {$fn} asks apiNmRequireWrite() first", $ok);
    }

    if ($BASE !== null) {
        $sess = 'zznmro' . bin2hex(random_bytes(4));
        $tok = bin2hex(random_bytes(16));
        $name = 'ZZ plain';
        file_put_contents(session_save_path() . '/sess_' . $sess,
            'analyst_id|i:' . $plain . ';analyst_name|s:' . strlen($name) . ':"' . $name . '";csrf_token|s:' . strlen($tok) . ':"' . $tok . '";');
        $http = function (string $path, ?array $json = null) use ($BASE, $sess, $tok) {
            $ch = curl_init($BASE . $path);
            $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sess,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $tok]];
            if ($json !== null) { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = json_encode($json); }
            curl_setopt_array($ch, $opt);
            $body = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $body];
        };
        [$c, $b] = $http('api/network-mapper/get_diagram.php?id=' . $diagramId);
        ok('HTTP: they can open the diagram', $c === 200 && str_contains($b, '"success":true'), substr($b, 0, 120));
        [$c, $b] = $http('api/network-mapper/list_diagrams.php');
        ok('HTTP: and list diagrams', str_contains($b, '"success":true'), substr($b, 0, 120));
        [$c, $b] = $http('api/network-mapper/save_diagram.php', ['id' => $diagramId, 'title' => 'ZZ-NMRO via http', 'nodes' => [], 'connectors' => []]);
        ok('HTTP: a save is refused as read only', $c === 403 && str_contains($b, '"code":"read_only"'), substr($b, 0, 120));
        [$c, $b] = $http('api/network-mapper/create_diagram.php', ['title' => 'ZZ-NMRO via http']);
        ok('HTTP: so is a new diagram', $c === 403);
        [$c, $b] = $http('api/network-mapper/create_version.php', ['parent_diagram_id' => $diagramId]);
        ok('HTTP: so is a new version', $c === 403);
        [$c, $b] = $http('api/network-mapper/delete_diagram.php', ['id' => $diagramId]);
        ok('HTTP: so is a delete', $c === 403);
        [$c, $b] = $http('api/network-mapper/articles.php', ['action' => 'add', 'diagram_id' => $diagramId, 'article_id' => 1]);
        ok('HTTP: so is relating an article', $c === 403);
        [$c, $b] = $http('api/network-mapper/icon_libraries.php', ['action' => 'delete', 'id' => 999999]);
        ok('HTTP: so is removing an icon set', $c === 403);
        [$c, $b] = $http('api/network-mapper/icon_libraries.php?action=libraries');
        ok('HTTP: but the icon sets can still be read', str_contains($b, '"success":true'), substr($b, 0, 120));
        [$c, $b] = $http('network-mapper/');
        ok('HTTP: the list marks itself read only', str_contains($b, 'class="module-read-only"') && str_contains($b, 'const NM_READ_ONLY = true'));
        ok('HTTP: and has no New button', !str_contains($b, "openNewModal()', "));
        [$c, $b] = $http('network-mapper/diagram.php?id=' . $diagramId);
        ok('HTTP: the editor marks itself read only', str_contains($b, 'class="module-read-only"') && str_contains($b, 'window.NM_READ_ONLY = true'));
        @unlink(session_save_path() . '/sess_' . $sess);
        ok('and the diagram is still unchanged', (string)$conn->query("SELECT title FROM network_diagrams WHERE id = {$diagramId}")->fetchColumn() === 'ZZ-NMRO diagram');
    } else {
        echo "  SKIP  HTTP checks (no base URL)\n";
    }
} catch (Throwable $e) {
    ok('no unexpected exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($grant) $conn->prepare("DELETE FROM analyst_modules WHERE analyst_id = ? AND module_key = 'network-mapper' AND access_level = 'read'")->execute([$plain]);
    foreach (array_map('intval', $conn->query("SELECT id FROM network_diagrams WHERE title LIKE 'ZZ-NMRO%'")->fetchAll(PDO::FETCH_COLUMN)) as $id) {
        try { NetworkMapperService::deleteDiagram($conn, $ctxAdmin, $id, true); } catch (Throwable $e) { /* counted below */ }
    }
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM network_diagrams WHERE title LIKE 'ZZ-NMRO%')
                                    + (SELECT COUNT(*) FROM analyst_modules WHERE analyst_id = {$plain} AND module_key = 'network-mapper')")->fetchColumn();
    echo "\nTidy: " . ($left === 0 ? 'nothing left behind' : "LEFT BEHIND: {$left} row(s)") . "\n";
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
