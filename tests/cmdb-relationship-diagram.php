<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #639: the CMDB relationship diagram.
 *
 *   php tests/cmdb-relationship-diagram.php        files only (in CI)
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/cmdb-relationship-diagram.php   (in the TEST install)
 *       also walks a real CI - read only, nothing is written
 *
 * Control: on the 7.15.0 files every check fails (none of it exists).
 *
 * @wiki CMDB-Relationship-Diagram-Developer-Guide
 */
chdir(__DIR__ . '/..');
$read = function (string $p): string { return is_file($p) ? str_replace("\r\n", "\n", (string)file_get_contents($p)) : ''; };
$pass = 0; $fail = 0;
/** Prints one ok or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}
echo "\nCMDB relationship diagram (GH #639)\n" . str_repeat('=', 60) . "\n";

$walk = $read('includes/cmdb_relationship_graph.php');
$api  = $read('api/cmdb/create_relationship_diagram.php');
$js   = $read('cmdb/object.js');
$page = $read('cmdb/object.php');
$imp  = $read('api/cmdb/create_impact_diagram.php');
$lang = require 'lang/en/cmdb.php';

ok('1. the Impact Diagram is still there, beside the new button',
    strpos($js, "createImpactDiagram(this)") !== false && strpos($js, 'onclick="openRelDiagram()"') !== false && strpos($imp, 'cmdbBlastRadius(') !== false);
ok('2a. the endpoint loads translations (its title and description use t())', strpos($api, "require_once '../../includes/i18n.php';") !== false);
ok('2. the endpoint needs CMDB access and Network Mapper write access, and refuses a GET',
    strpos($api, "requireModuleAccessJson('cmdb');") !== false && strpos($api, "requireModuleWriteJson('network-mapper');") !== false
    && strpos($api, 'csrfRequireWriteMethod();') !== false && strpos($api, 'analystCanAccessCmdbObject(') !== false);
ok('3. it walks both ways, and keeps each relationship in its own direction',
    strpos($walk, 'WHERE r.from_object_id IN ($ph) $typeSql $gate') !== false && strpos($walk, 'WHERE r.to_object_id IN ($ph) $typeSql $gate') !== false
    && strpos($walk, "'from' => (int)\$e['from_object_id'], 'to' => (int)\$e['to_object_id']") !== false);
ok('4. it ignores the impact settings (no impact_direction or spreads_impact filter)',
    $walk !== '' && strpos($walk, 'impact_direction') === false && strpos($walk, 'spreads_impact = 1') === false);
ok('5. 1-3 hops, 2 by default; parent/children and property links on unless unticked',
    strpos($walk, '$depth = max(1, min(3, $depth));') !== false && strpos($api, ": 2;") !== false
    && strpos($api, "\$withParent = !array_key_exists('parent', \$in) || !empty(\$in['parent']);") !== false
    && strpos($page, 'id="o2RdParent" checked') !== false && strpos($page, 'id="o2RdProps" checked') !== false && strpos($page, '<option value="2" selected>') !== false);
ok('6. the company gate and retired CIs, as the impact walk', strpos($walk, 'COALESCE(o.tenant_id, ?) = ?') !== false && strpos($walk, "cmdbNotRetiredSql(\$conn, 'o')") !== false);
ok('7. capped, nearest first, and said', strpos($walk, 'const RELGRAPH_MAX_NODES = 150;') !== false && strpos($api, "desc_truncated") !== false);
ok('8. the description records the start CI, the depth, what was included and the date',
    isset($lang['relationship_diagram']['desc']) && strpos($lang['relationship_diagram']['desc'], '{name}') !== false && strpos($lang['relationship_diagram']['desc'], '{depth}') !== false
    && strpos($lang['relationship_diagram']['desc'], '{date}') !== false && strpos($lang['relationship_diagram']['desc'], '{what}') !== false);
ok('9. every type ticked is sent as null, so a type added later is included', strpos($js, 'type_ids: chosen.length === boxes.length ? null : chosen,') !== false);
$missing = [];
foreach (['button', 'heading', 'depth', 'hops_1', 'hops_2', 'hops_3', 'types', 'parent', 'properties', 'create', 'cancel', 'empty', 'failed', 'title', 'contains'] as $k) if (!isset($lang['relationship_diagram'][$k])) $missing[] = $k;
ok('10. every label exists', !$missing, implode(', ', $missing));

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected) {
    require_once 'config.php';
    require_once 'includes/functions.php';
    require_once 'includes/cmdb_relationship_graph.php';
    $conn = connectToDatabase();
    if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the test database config.php points at.\n");
    // The CI with the most relationships.
    $root = (int)$conn->query("SELECT x.id FROM (SELECT from_object_id AS id FROM cmdb_object_relationships UNION ALL SELECT to_object_id FROM cmdb_object_relationships) x GROUP BY x.id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
    if (!$root) exit("The test install has no CMDB relationships.\n");
    echo "\n  (database: CI $root, read only)\n";
    $scope = cmdbImpactTenantScope($conn, $root);
    $g1 = cmdbRelationshipGraph($conn, $root, $scope, 1, null, true, true);
    $g2 = cmdbRelationshipGraph($conn, $root, $scope, 2, null, true, true);
    $direct = (int)$conn->query("SELECT COUNT(DISTINCT IF(from_object_id = $root, to_object_id, from_object_id)) FROM cmdb_object_relationships WHERE from_object_id = $root OR to_object_id = $root")->fetchColumn();
    ok('11. one hop holds at least every directly related CI', count($g1['nodes']) - 1 >= min($direct, RELGRAPH_MAX_NODES - 1), [count($g1['nodes']) - 1, $direct]);
    ok('12. two hops hold everything one hop does, and every CI is within its depth',
        !array_diff(array_keys($g1['nodes']), array_keys($g2['nodes'])) && max(array_column($g2['nodes'], 'depth')) <= 2);
    $bad = [];
    foreach ($g2['edges'] as $e) {
        if ($e['kind'] !== 'relationship') continue;
        $row = $conn->query("SELECT from_object_id, to_object_id FROM cmdb_object_relationships WHERE id = " . (int)$e['rel_id'])->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['from_object_id'] !== $e['from'] || (int)$row['to_object_id'] !== $e['to']) $bad[] = $e['rel_id'];
    }
    ok('13. every relationship arrow runs from -> to, as recorded', !$bad && $g2['edges'], $bad);
    $noTypes = cmdbRelationshipGraph($conn, $root, $scope, 2, [], false, false);
    ok('14. no type ticked, no parent, no properties: nothing but the CI itself', count($noTypes['nodes']) === 1 && !$noTypes['edges']);
    $ids = array_keys($g2['nodes']);
    ok('15. every edge joins two CIs on the diagram', !array_filter($g2['edges'], fn($e) => !in_array($e['from'], $ids, true) || !in_array($e['to'], $ids, true)));
}

echo str_repeat('-', 60) . "\n" . ($fail ? 'FAILED' : 'PASSED') . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
