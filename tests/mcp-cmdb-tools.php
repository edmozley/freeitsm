<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 2 - CMDB (wiki MCP-Expansion-Design): the CMDB assistant's read tools
 * now read through CmdbService (classesFor, classDetailFor, relationshipTypes, assetTypeNames,
 * objectNamesFor), and the new MCP / Talk tool ci_summary reads findObjectsFor() /
 * objectSummaryFor() - the same functions, in the reader's companies.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-cmdb-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, a ZZ
 * class with a dropdown property, a ZZ relationship type and ZZ CIs; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/cmdb/assistant.php';
require_once 'includes/services/cmdb.php';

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

$tag = 'ZZMD' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'objects' => [], 'classes' => [], 'reltypes' => []];
try {
    foreach (['A', 'B'] as $x) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $x", strtolower("$tag-$x")]);
        $made['tenants'][$x] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));
    $mk = function (string $who, int $all) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $all]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $key = strtolower($tag) . '_server';
    $conn->prepare("INSERT INTO cmdb_classes (class_key, name, description, is_active) VALUES (?, ?, 'ZZ test class', 1)")->execute([$key, "$tag Server"]);
    $cls = $made['classes'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_class_properties (class_id, property_key, label, property_type, is_required) VALUES (?, 'tier', 'Tier', 'dropdown', 1)")->execute([$cls]);
    $prop = (int)$conn->lastInsertId();
    foreach (['Gold', 'Silver'] as $i => $v) $conn->prepare("INSERT INTO cmdb_class_property_options (property_id, option_value, display_order) VALUES (?, ?, ?)")->execute([$prop, $v, $i]);
    $conn->prepare("INSERT INTO cmdb_relationship_types (verb, inverse_verb, impact_direction, is_active) VALUES (?, ?, 'to_from', 1)")->execute(["$tag runs on", "$tag hosts"]);
    $rt = $made['reltypes'][] = (int)$conn->lastInsertId();

    $ci = function (string $name, int $tenant, array $x = []) use ($conn, $cls, &$made): int {
        $conn->prepare("INSERT INTO cmdb_objects (class_id, name, tenant_id, is_planned, parent_id) VALUES (?, ?, ?, ?, ?)")->execute([$cls, $name, $tenant, (int)!empty($x['planned']), $x['parent'] ?? null]);
        return $made['objects'][$name] = (int)$conn->lastInsertId();
    };
    $san = $ci("$tag SAN01", $A);
    $exch = $ci("$tag EXCH01", $A);
    $exch2 = $ci("$tag EXCH012", $A, ['planned' => 1]);
    $bApp = $ci("$tag BAPP", $B);
    $rel = fn(int $from, int $to) => $conn->prepare("INSERT INTO cmdb_object_relationships (from_object_id, to_object_id, relationship_type_id) VALUES (?, ?, ?)")->execute([$from, $to, $rt]);
    $rel($exch, $san);   // EXCH01 runs on SAN01: a SAN failure affects EXCH01
    $rel($bApp, $san);   // company B's app runs on A's SAN

    $apiKey = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nThe CMDB assistant's reads, through CmdbService\n";
    $r = cmdbAssistRead($conn, $A, 'list_classes', []);
    ok('list_classes: the class, company A\'s CI count (3, not 4), its property', str_contains($r, "$key \"$tag Server\" - 3 CIs here - properties: tier:dropdown"), $r);
    $r = cmdbAssistRead($conn, $B, 'list_classes', []);
    ok('...for company B: 1', str_contains($r, "$key \"$tag Server\" - 1 CIs here"), $r);
    $r = cmdbAssistRead($conn, $A, 'get_class', ['class_key' => $key]);
    ok('get_class: description, count, the dropdown with its options', str_contains($r, "\"$tag Server\" - ZZ test class") && str_contains($r, '3 CIs in this company.') && str_contains($r, '- tier "Tier" dropdown, required, options: Gold / Silver'), $r);
    ok('get_class: an unknown class says so', str_contains(cmdbAssistRead($conn, $A, 'get_class', ['class_key' => 'zz_nope']), 'No such class'));
    $r = cmdbAssistRead($conn, $A, 'list_objects', ['class_key' => $key, 'search' => 'EXCH']);
    ok("list_objects: company A's, searched", str_contains($r, "$tag EXCH01") && str_contains($r, "$tag EXCH012") && !str_contains($r, "$tag SAN01") && !str_contains($r, "$tag BAPP"), $r);
    ok("list_objects: not company B's from A", !str_contains(cmdbAssistRead($conn, $A, 'list_objects', ['class_key' => $key]), "$tag BAPP"));
    ok('list_relationship_types: the verb pair and its direction', str_contains(cmdbAssistRead($conn, $A, 'list_relationship_types', []), "\"$tag runs on\" / \"$tag hosts\" - a failure of the target affects the source"));
    ok('list_asset_types still answers', !str_contains(cmdbAssistRead($conn, $A, 'list_asset_types', []), 'could not be read'));

    echo "\nci_summary\n";
    $r = mcpToolCiSummary($conn, ['ci' => "$tag EXCH01"], $full, $apiKey($full, null));
    ok('the exact name wins over the longer one that contains it', str_starts_with($r, "$tag EXCH01 - $tag Server, in service."), $r);
    ok('its relationship worded from it, with the failure direction', str_contains($r, "- $tag runs on $tag SAN01 (its failure affects this CI)"), $r);
    $r = mcpToolCiSummary($conn, ['ci' => "$tag SAN01"], $full, $apiKey($full, null));
    ok('the other end: the inverse verb and the other direction', str_contains($r, "- $tag hosts $tag EXCH01 (this CI's failure affects it)") && str_contains($r, "- $tag hosts $tag BAPP"), $r);
    $r = mcpToolCiSummary($conn, ['ci' => "$tag SAN01"], $onlyA, $apiKey($onlyA, [$A]));
    ok("an A-only analyst: the company B CI counted, not named", !str_contains($r, "$tag BAPP") && str_contains($r, 'And 1 relationship(s) with CIs in companies you cannot see'), $r);
    ok('a company B CI: not found for an A-only analyst', str_contains(mcpToolCiSummary($conn, ['ci' => "$tag BAPP"], $onlyA, $apiKey($onlyA, [$A])), 'No configuration item you can see'));
    ok('POSITIVE CONTROL: found by one who sees B', str_starts_with(mcpToolCiSummary($conn, ['ci' => "$tag BAPP"], $full, $apiKey($full, null)), "$tag BAPP - "));
    ok('a key narrowed to A: not found', str_contains(mcpToolCiSummary($conn, ['ci' => "$tag BAPP"], $full, $apiKey($full, [$A])), 'No configuration item you can see'));
    ok('a scope naming B for an A-only analyst does not widen', str_contains(mcpToolCiSummary($conn, ['ci' => "$tag BAPP"], $onlyA, $apiKey($onlyA, [$B])), 'No configuration item you can see'));
    ok('planned says so', str_contains(mcpToolCiSummary($conn, ['ci' => "$tag EXCH012"], $full, $apiKey($full, null)), ', planned.'));
    ok('several partial matches: asks which', str_contains(mcpToolCiSummary($conn, ['ci' => "$tag EX"], $full, $apiKey($full, null)), 'which one?'));

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('ci_summary: CMDB, company safe, not sensitive', ($t['ci_summary']['module'] ?? '') === 'cmdb' && !empty($t['ci_summary']['company_safe']) && empty($t['ci_summary']['sensitive']));
    ok('offered to a company-limited key and to Talk', mcpToolAllowed($conn, $apiKey($full, [$A]), $t['ci_summary']) && mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t['ci_summary']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['objects'] as $id) {
        $conn->prepare('DELETE FROM cmdb_object_relationships WHERE from_object_id = ? OR to_object_id = ?')->execute([$id, $id]);
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'cmdb_object' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM cmdb_objects WHERE id = ?')->execute([$id]);
    }
    foreach ($made['reltypes'] as $id) $conn->prepare('DELETE FROM cmdb_relationship_types WHERE id = ?')->execute([$id]);
    foreach ($made['classes'] as $id) {
        $conn->prepare('DELETE o FROM cmdb_class_property_options o JOIN cmdb_class_properties p ON p.id = o.property_id WHERE p.class_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM cmdb_class_properties WHERE class_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM cmdb_classes WHERE id = ?')->execute([$id]);
    }
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
