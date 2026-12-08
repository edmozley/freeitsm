<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 3 - Network and Process Mapper (wiki MCP-Expansion-Design): find_diagram
 * over DiagramSearch - latest network diagram versions by title, description or a placed CMDB
 * item; process maps by title, description or a step. Not company_safe (diagrams have no company).
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-diagram-tools.php
 *
 * ZZ analysts (one without the Process Mapper), a ZZ CMDB class and item, ZZ network diagrams
 * (an old version and its latest), a ZZ process map; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/diagram_search.php';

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

$tag = 'ZZMG' . strtoupper(bin2hex(random_bytes(2)));
$made = ['analysts' => [], 'diagrams' => [], 'processes' => [], 'objects' => [], 'classes' => [], 'tenants' => [], 'access' => []];
try {
    $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company A", strtolower("$tag-a")]);
    $A = $made['tenants'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                    VALUES (?, '!', 'ZZ all', ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(["{$tag}all", strtolower("{$tag}all@example.invalid")]);
    $all = $made['analysts'][] = (int)$conn->lastInsertId();
    // One with the Network Mapper only.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                    VALUES (?, '!', 'ZZ net', ?, 1, 0, 0, 1, UTC_TIMESTAMP())")->execute(["{$tag}net", strtolower("{$tag}net@example.invalid")]);
    $netOnly = $made['analysts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'network-mapper')")->execute([$netOnly]);

    $conn->prepare("INSERT INTO cmdb_classes (class_key, name, is_active) VALUES (?, ?, 1)")->execute([strtolower($tag) . '_switch', "$tag Switch"]);
    $cls = $made['classes'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_objects (class_id, name, tenant_id) VALUES (?, ?, ?)")->execute([$cls, "$tag CORE-SW1", $A]);
    $sw = $made['objects'][] = (int)$conn->lastInsertId();

    $dia = function (string $title, ?int $parent, ?string $ver) use ($conn, &$made): int {
        $conn->prepare("INSERT INTO network_diagrams (title, description, parent_diagram_id, version_label) VALUES (?, 'ZZ', ?, ?)")->execute([$title, $parent, $ver]);
        return $made['diagrams'][] = (int)$conn->lastInsertId();
    };
    $v1 = $dia("$tag Head office LAN", null, 'v1');
    $v2 = $dia("$tag Head office LAN", $v1, 'v2');
    foreach ([$v1, $v2] as $d) $conn->prepare("INSERT INTO network_diagram_nodes (diagram_id, cmdb_object_id) VALUES (?, ?)")->execute([$d, $sw]);
    $dia("$tag Wifi survey", null, null);

    $conn->prepare("INSERT INTO processes (title, description) VALUES (?, 'ZZ')")->execute(["$tag Onboarding"]);
    $proc = $made['processes'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO process_steps (process_id, label) VALUES (?, ?)")->execute([$proc, "Patch $tag CORE-SW1 port"]);

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nfind_diagram\n";
    $r = mcpToolFindDiagram($conn, ['words' => "$tag CORE-SW1"], $all, $key($all, null));
    ok('the network diagram placing the item, latest version only', str_contains($r, "1 network diagram(s):\n- \"$tag Head office LAN\" (v2) - shows $tag CORE-SW1") && !str_contains($r, '(v1)'), $r);
    ok('the process map whose step names it', str_contains($r, "- \"$tag Onboarding\" - steps: Patch $tag CORE-SW1 port"), $r);
    $r = mcpToolFindDiagram($conn, ['words' => "$tag Wifi"], $all, $key($all, null));
    ok('a diagram by its title', str_contains($r, "\"$tag Wifi survey\" - by its title or description"), $r);
    ok('nothing: says what was searched', str_contains(mcpToolFindDiagram($conn, ['words' => "$tag nothing-here"], $all, $key($all, null)), 'No network diagrams or process maps mention'));
    $r = mcpToolFindDiagram($conn, ['words' => "$tag CORE-SW1"], $netOnly, $key($netOnly, null));
    ok('without the Process Mapper: network diagrams only', str_contains($r, "$tag Head office LAN") && !str_contains($r, "$tag Onboarding"), $r);

    echo "\nWho is offered it - NOT company safe\n";
    $t = mcpTools();
    ok('find_diagram: no module, not company safe, not sensitive', $t['find_diagram']['module'] === null && empty($t['find_diagram']['company_safe']) && empty($t['find_diagram']['sensitive']));
    ok('offered to a key that sees every company', mcpToolAllowed($conn, $key($all, null), $t['find_diagram']));
    ok('NOT offered to a key limited to some companies', !mcpToolAllowed($conn, $key($all, [$A]), $t['find_diagram']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (array_reverse($made['diagrams']) as $id) { $conn->prepare('DELETE FROM network_diagram_nodes WHERE diagram_id = ?')->execute([$id]); $conn->prepare('DELETE FROM network_diagrams WHERE id = ?')->execute([$id]); }
    foreach ($made['processes'] as $id) { $conn->prepare('DELETE FROM process_steps WHERE process_id = ?')->execute([$id]); $conn->prepare('DELETE FROM processes WHERE id = ?')->execute([$id]); }
    foreach ($made['objects'] as $id) { try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'cmdb_object' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {} $conn->prepare('DELETE FROM cmdb_objects WHERE id = ?')->execute([$id]); }
    foreach ($made['classes'] as $id) $conn->prepare('DELETE FROM cmdb_classes WHERE id = ?')->execute([$id]);
    foreach ($made['analysts'] as $id) { try { $conn->prepare('DELETE FROM analyst_modules WHERE analyst_id = ?')->execute([$id]); } catch (Throwable $e) {} $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) {} }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
