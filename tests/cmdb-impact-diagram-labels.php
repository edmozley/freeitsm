<?php
/* 🔴 NEVER OVER THE WEB. It writes to the real tables and tidies up in `finally`. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #638: the Impact Diagram's connector labels read the same way as its arrows.
 *
 * The diagram draws each arrow from the cause to the affected CI. Its label used to be
 * via_label, which reads from the AFFECTED CI back ("App depends on DB") - so the arrow
 * DB -> App was labelled "depends on" and read backwards. Now each hop also carries
 * via_arrow_label, which reads along the arrow ("DB is depended on by App").
 *
 *   App --depends on--> DB        (to_from: DB failing affects App)
 *   Host --hosts--> App           (from_to: Host failing affects App)
 *
 * Checks both directions in the walk (cmdbBlastRadius) and, over HTTP, on the connectors
 * of a diagram made by api/cmdb/create_impact_diagram.php; and that via_label - the panel's
 * sentence - is unchanged. Everything is ZZDL-prefixed and removed in `finally`.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<that install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/cmdb-impact-diagram-labels.php
 *
 * Control: on the 7.13.0 files the arrow-label checks fail (no via_arrow_label; the diagram's
 * labels are the backwards ones).
 *
 * @wiki CMDB-Impact-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/cmdb_impact.php';
require_once __DIR__ . '/../includes/services/cmdb.php';
require_once __DIR__ . '/../includes/services/network_mapper.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Set FREEITSM_TEST_DATABASE to the database config.php uses.\n"; exit(1); }

$admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$cis = []; $types = []; $diagrams = []; $sessions = [];
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
$tag = bin2hex(random_bytes(2));

try {
    $classId = (int)$conn->query("SELECT c.id FROM cmdb_classes c WHERE c.is_active = 1 AND NOT EXISTS (SELECT 1 FROM cmdb_class_properties p
        WHERE p.class_id = c.id AND p.is_required = 1) ORDER BY c.id LIMIT 1")->fetchColumn();
    if (!$classId) { echo "(skipped: needs a CMDB class with no required properties)\n"; exit(0); }
    $ci = function (string $name) use ($conn, $ctx, $classId, &$cis): int {
        return $cis[$name] = (int)CmdbService::saveObject($conn, $ctx, ['name' => "ZZDL $name", 'class_id' => $classId])['id'];
    };
    $type = function (string $verb, string $inverse, string $direction) use ($conn, &$types, $tag): int {
        $conn->prepare("INSERT INTO cmdb_relationship_types (verb, inverse_verb, impact_direction, is_active) VALUES (?, ?, ?, 1)")
            ->execute(["ZZDL $verb $tag", "ZZDL $inverse $tag", $direction]);
        return $types[] = (int)$conn->lastInsertId();
    };
    $depends = $type('depends on', 'is depended on by', CMDB_IMPACT_TO_FROM);
    $hosts   = $type('hosts', 'is hosted on', CMDB_IMPACT_FROM_TO);
    foreach (['App', 'DB', 'Host'] as $n) $ci($n);
    CmdbService::createRelationship($conn, $ctx, $cis['App'], ['to_object_id' => $cis['DB'], 'relationship_type_id' => $depends]);
    CmdbService::createRelationship($conn, $ctx, $cis['Host'], ['to_object_id' => $cis['App'], 'relationship_type_id' => $hosts]);

    $node = function (int $root, int $id) use ($conn) {
        foreach (cmdbBlastRadius($conn, $root)['nodes'] as $n) if ((int)$n['id'] === $id) return $n;
        return null;
    };

    echo "\nThe walk\n";
    $a = $node($cis['DB'], $cis['App']);
    ok('DB failing reaches App', $a !== null);
    ok('the panel still reads from App: "depends on" DB', ($a['via_label'] ?? '') === "ZZDL depends on $tag", $a['via_label'] ?? '');
    ok('the arrow DB -> App reads "is depended on by"', ($a['via_arrow_label'] ?? null) === "ZZDL is depended on by $tag", json_encode($a['via_arrow_label'] ?? null));
    $b = $node($cis['Host'], $cis['App']);
    ok('Host failing reaches App', $b !== null);
    ok('the panel still reads from App: "is hosted on" Host', ($b['via_label'] ?? '') === "ZZDL is hosted on $tag", $b['via_label'] ?? '');
    ok('the arrow Host -> App reads "hosts"', ($b['via_arrow_label'] ?? null) === "ZZDL hosts $tag", json_encode($b['via_arrow_label'] ?? null));

    if ($url !== '') {
        echo "\nThe Impact Diagram (over HTTP)\n";
        $sid = 'zzdl' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $sessions[] = "$sessDir/sess_$sid";
        $make = function (int $root) use ($url, $sid, $csrf, $conn, &$diagrams): array {
            $ch = curl_init("$url/api/cmdb/create_impact_diagram.php");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode(['object_id' => $root]), CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $csrf"]]);
            $r = json_decode((string)curl_exec($ch), true) ?: [];
            $d = (int)($r['diagram_id'] ?? 0);
            if (!$d) return ['error' => $r];
            $diagrams[] = $d;
            $st = $conn->prepare('SELECT fn.cmdb_object_id AS f, tn.cmdb_object_id AS t, c.label FROM network_diagram_connectors c
                                    JOIN network_diagram_nodes fn ON fn.id = c.from_node_id JOIN network_diagram_nodes tn ON tn.id = c.to_node_id WHERE c.diagram_id = ?');
            $st->execute([$d]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        };
        $c = $make($cis['DB']);
        $e = array_values(array_filter($c, fn($x) => (int)($x['f'] ?? 0) === $cis['DB'] && (int)$x['t'] === $cis['App']))[0] ?? null;
        ok('the diagram draws DB -> App labelled "is depended on by"', ($e['label'] ?? '') === "ZZDL is depended on by $tag", json_encode($e ?? $c));
        $c = $make($cis['Host']);
        $e = array_values(array_filter($c, fn($x) => (int)($x['f'] ?? 0) === $cis['Host'] && (int)$x['t'] === $cis['App']))[0] ?? null;
        ok('the diagram draws Host -> App labelled "hosts"', ($e['label'] ?? '') === "ZZDL hosts $tag", json_encode($e ?? $c));
    } else {
        echo "  (diagram checks skipped: set FREEITSM_TEST_URL)\n";
    }
} catch (Throwable $e) {
    $fail++;
    echo "  FAIL  unexpected: " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    foreach ($diagrams as $d) { try { NetworkMapperService::deleteDiagram($conn, $ctx, $d); } catch (Throwable $e) { echo '  (diagram ' . $d . ' not deleted: ' . $e->getMessage() . ")\n"; } }
    foreach ($cis as $id) { try { CmdbService::deleteObject($conn, $ctx, $id); } catch (Throwable $e) {} }
    foreach ($types as $t) { try { $conn->prepare('DELETE FROM cmdb_relationship_types WHERE id = ?')->execute([$t]); } catch (Throwable $e) {} }
    foreach ($sessions as $s) @unlink($s);
    $left = (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZDL %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM cmdb_relationship_types WHERE verb LIKE 'ZZDL %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM network_diagrams WHERE title LIKE 'Impact: ZZDL %'")->fetchColumn();
    ok('nothing left behind', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
