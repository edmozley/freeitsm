<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Retiring a configuration item - it leaves service without being deleted (GH #510).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/cmdb-retire.php
 *
 * Through the real CmdbService, the blast-radius engine and the list / picker
 * endpoints as a signed-in analyst, over a ZZ510 class and CIs removed at the end:
 *   - retiring keeps the CI, its relationships and its history, and retires the CI
 *     beneath it too;
 *   - a retired CI is out of the list (unless include_retired), the picker and the
 *     class count, and out of "If this failed" - nothing is reached through it;
 *   - each CI changed gets a 'retired' history row; returning to service undoes it
 *     all and brings it back into the blast radius;
 *   - the REST API serialises "retired".
 *
 * @wiki CMDB-History-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/cmdb.php';
require_once __DIR__ . '/../includes/cmdb_impact.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nCMDB: retiring a CI (GH #510)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes CIs (and removes them).\n");
}
if (!cmdbRetiredReady($conn)) { echo "  SKIP  run Database Verification first: no cmdb_objects.retired_datetime\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$type = (int)$conn->query("SELECT id FROM cmdb_relationship_types WHERE is_active = 1 AND impact_direction IS NOT NULL AND impact_direction <> '' ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin || !$type) { echo "  SKIP  needs an administrator and an impact-carrying relationship type\n"; exit(0); }
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ Person');
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zz510' . bin2hex(random_bytes(6));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zz510";is_admin|i:1;csrf_token|s:1:"x";');
$get = function (string $path) use ($url, $sid): array {
    $ch = curl_init("$url/api/cmdb/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$blast = fn(int $root) => array_map('intval', array_column(cmdbBlastRadius($conn, $root)['nodes'], 'id'));

$classId = 0; $made = [];
try {
    $conn->prepare("INSERT INTO cmdb_classes (class_key, name, is_active) VALUES (?, 'ZZ510 Kit', 1)")->execute(['zz510_' . bin2hex(random_bytes(3))]);
    $classId = (int)$conn->lastInsertId();
    $mk = function (string $name, ?int $parent = null) use ($conn, $ctx, $classId, &$made): int {
        return $made[] = CmdbService::saveObject($conn, $ctx, ['name' => $name, 'class_id' => $classId, 'parent_id' => $parent])['id'];
    };
    $ups = $mk('ZZ510-UPS');
    $srv = $mk('ZZ510-SRV');
    $card = $mk('ZZ510-SRV-NIC', $srv);   // beneath the server
    $app = $mk('ZZ510-APP');
    // Wire the impact so the UPS failing reaches the server, and the server reaches the app.
    $dir = $conn->query("SELECT impact_direction FROM cmdb_relationship_types WHERE id = $type")->fetchColumn();
    $link = fn(int $affected, int $cause) => $dir === CMDB_IMPACT_TO_FROM
        ? CmdbService::createRelationship($conn, $ctx, $affected, ['to_object_id' => $cause, 'relationship_type_id' => $type])
        : CmdbService::createRelationship($conn, $ctx, $cause, ['to_object_id' => $affected, 'relationship_type_id' => $type]);
    $link($srv, $ups); $link($app, $srv);
    ok('before: the UPS failing reaches the server and the app', !array_diff([$srv, $app], $blast($ups)), json_encode($blast($ups)));

    $n = CmdbService::retireObject($conn, $ctx, $srv, true, true);
    ok('retiring the server retires the CI beneath it too', $n === 2, (string)$n);
    ok('...and keeps them, with their relationships', (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE id IN ($srv, $card)")->fetchColumn() === 2
        && (int)$conn->query("SELECT COUNT(*) FROM cmdb_object_relationships WHERE from_object_id = $srv OR to_object_id = $srv")->fetchColumn() === 2);
    ok('each gets a retired history row', ($r = cmdbHistoryFor($conn, $card, fn($i) => true)) && $r[0]['kind'] === 'retired' && $r[0]['new'] === '1', json_encode($r[0] ?? null));
    $after = $blast($ups);
    ok('If this failed: the retired server is not affected, and nothing is reached through it', !in_array($srv, $after, true) && !in_array($app, $after, true), json_encode($after));

    $list = $get('get_objects.php?class_id=' . $classId);
    $names = array_column($list['objects'] ?? $list['data'] ?? [], 'name');
    ok('the list leaves it out', !in_array('ZZ510-SRV', $names, true) && in_array('ZZ510-UPS', $names, true), json_encode($names));
    $list = $get('get_objects.php?include_retired=1&class_id=' . $classId);
    $rows = $list['objects'] ?? $list['data'] ?? [];
    $srvRow = array_values(array_filter($rows, fn($o) => $o['name'] === 'ZZ510-SRV'))[0] ?? null;
    ok('...unless Show retired, which marks it', $srvRow && !empty($srvRow['retired_datetime']), json_encode($srvRow));
    $pick = $get('search_objects.php?q=ZZ510');
    $picked = array_column($pick['objects'] ?? $pick['results'] ?? [], 'name');
    ok('the picker does not offer it', !in_array('ZZ510-SRV', $picked, true) && in_array('ZZ510-UPS', $picked, true), json_encode($picked));
    $classes = $get('get_classes.php');
    $cls = array_values(array_filter($classes['classes'] ?? [], fn($c) => (int)$c['id'] === $classId))[0] ?? [];
    ok('the class count leaves out the two retired', (int)($cls['object_count'] ?? -1) === 2, json_encode($cls['object_count'] ?? null));

    require_once __DIR__ . '/../api/v1/lib/response.php';
    require_once __DIR__ . '/../api/v1/lib/auth.php';
    require_once __DIR__ . '/../api/v1/resources/cmdb.php';
    $row = $conn->query("SELECT o.*, c.name AS class_name, c.class_key, NULL AS company_name FROM cmdb_objects o JOIN cmdb_classes c ON c.id = o.class_id WHERE o.id = $srv")->fetch(PDO::FETCH_ASSOC);
    $ser = apiCmdbSerializeObject($row);
    ok('the REST API says retired', $ser['retired'] === true && $ser['retired_at'] !== null, json_encode($ser));

    $n = CmdbService::retireObject($conn, $ctx, $srv, false, true);
    ok('returning to service brings both back', $n === 2 && (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE id IN ($srv, $card) AND retired_datetime IS NULL")->fetchColumn() === 2);
    ok('...and into If this failed again', !array_diff([$srv, $app], $blast($ups)), json_encode($blast($ups)));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach (array_reverse($made) as $id) { try { CmdbService::deleteObject($conn, $ctx, $id); } catch (Throwable $e) {} }
    if ($made) $conn->exec("DELETE FROM cmdb_object_history WHERE object_id IN (" . implode(',', array_map('intval', $made)) . ")");
    if ($classId) $conn->prepare("DELETE FROM cmdb_classes WHERE id = ?")->execute([$classId]);
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZ510%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
