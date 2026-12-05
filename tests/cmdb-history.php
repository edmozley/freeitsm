<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A change history for each CMDB configuration item (GH #508).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/cmdb-history.php
 *
 * Through the real CmdbService over a ZZ508 class with one text property and three
 * CIs, all removed at the end (the service commits its own transactions, so this
 * cannot roll back). Pins:
 *   - create writes 'created'; a rename writes the old and new name; a property
 *     change writes its key with old and new; an unchanged save writes nothing;
 *   - the source: a person in the app, an API key ('api'), discovery
 *     (ActorContext::system) and the CMDB assistant;
 *   - a relationship is stored once and read from BOTH ends, each with its own verb;
 *     removing it is recorded too;
 *   - a CI the reader may not see is not named (other_hidden);
 *   - deleting a CI writes one 'deleted' row with its class and descendant count,
 *     and its history is still readable afterwards;
 *   - GET /cmdb/objects/{id}/history is a route.
 *
 * @wiki CMDB-History-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/cmdb.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nCMDB: each CI's change history (GH #508)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes CIs (and removes them).\n");
}
if (!cmdbHistoryReady($conn)) { echo "  SKIP  run Database Verification first: no cmdb_object_history\n"; exit(0); }
ok('GET /cmdb/objects/{id}/history is a route', str_contains(file_get_contents(__DIR__ . '/../api/v1/lib/routes.php'), "'apiCmdbObjectHistory'"));

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$type = $conn->query("SELECT id, verb, inverse_verb FROM cmdb_relationship_types WHERE is_active = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$admin || !$type) { echo "  SKIP  needs an administrator and a relationship type\n"; exit(0); }
$app = new ActorContext($admin, null, 'ui', 'en', 'ZZ Person');
$api = new ActorContext($admin, null, 'api', 'en', 'ZZ key');
$discovery = ActorContext::system('Hyper-V: ZZ508');
$all = fn(int $id) => true;
$rows = fn(int $id, ?callable $see = null) => cmdbHistoryFor($conn, $id, $see ?? $all);
$kinds = fn(array $h) => array_column($h, 'kind');

$classId = 0; $made = [];
try {
    $conn->prepare("INSERT INTO cmdb_classes (class_key, name, is_active) VALUES (?, 'ZZ508 Server', 1)")->execute(['zz508_' . bin2hex(random_bytes(3))]);
    $classId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_class_properties (class_id, property_key, label, property_type, is_required) VALUES (?, 'os', 'Operating system', 'text', 0)")->execute([$classId]);

    $a = CmdbService::saveObject($conn, $app, ['name' => 'ZZ508-HOST', 'class_id' => $classId, 'properties' => ['os' => 'Windows 2019']])['id']; $made[] = $a;
    $b = CmdbService::saveObject($conn, $app, ['name' => 'ZZ508-VM', 'class_id' => $classId])['id']; $made[] = $b;
    $h = $rows($a);
    ok('create writes one created row, in the app', $kinds($h) === ['created'] && $h[0]['source'] === 'app' && $h[0]['who'] === 'ZZ Person', json_encode($h));

    CmdbService::saveObject($conn, $app, ['id' => $a, 'name' => 'ZZ508-HOST-1']);
    $h = $rows($a);
    ok('a rename keeps the old and new name', $h[0]['kind'] === 'name' && $h[0]['old'] === 'ZZ508-HOST' && $h[0]['new'] === 'ZZ508-HOST-1', json_encode($h[0]));

    CmdbService::saveObject($conn, $api, ['id' => $a, 'properties' => ['os' => 'Windows 2022']]);
    $h = $rows($a);
    ok('a property change keeps its key, label, old and new - through the API', $h[0]['kind'] === 'property' && $h[0]['field'] === 'os'
        && $h[0]['label'] === 'Operating system' && $h[0]['old'] === 'Windows 2019' && $h[0]['new'] === 'Windows 2022' && $h[0]['source'] === 'api', json_encode($h[0]));
    $before = count($rows($a));
    CmdbService::saveObject($conn, $app, ['id' => $a, 'name' => 'ZZ508-HOST-1', 'properties' => ['os' => 'Windows 2022']]);
    ok('a save that changes nothing writes nothing', count($rows($a)) === $before, (string)count($rows($a)));

    $rel = CmdbService::createRelationship($conn, $discovery, $b, ['to_object_id' => $a, 'relationship_type_id' => (int)$type['id']]);
    $fromB = array_values(array_filter($rows($b), fn($r) => $r['kind'] === 'relationship'));
    $toA   = array_values(array_filter($rows($a), fn($r) => $r['kind'] === 'relationship'));
    ok('a relationship shows on its from CI with the verb', ($fromB[0]['verb'] ?? '') === $type['verb'] && ($fromB[0]['other_id'] ?? 0) === $a && $fromB[0]['action'] === 'added', json_encode($fromB[0] ?? null));
    ok('...and on its to CI with the inverse verb', ($toA[0]['verb'] ?? '') === $type['inverse_verb'] && ($toA[0]['other_id'] ?? 0) === $b, json_encode($toA[0] ?? null));
    ok('...stored once', (int)$conn->query("SELECT COUNT(*) FROM cmdb_object_history WHERE field_kind = 'relationship' AND ((object_id = $a AND ref_object_id = $b) OR (object_id = $b AND ref_object_id = $a))")->fetchColumn() === 1);
    ok('discovery made it', ($fromB[0]['source'] ?? '') === 'discovery', json_encode($fromB[0]['source'] ?? null));
    $hidden = array_values(array_filter($rows($a, fn(int $id) => $id !== $b), fn($r) => $r['kind'] === 'relationship'));
    ok('a CI the reader may not see is not named', array_key_exists('other_name', $hidden[0] ?? []) && $hidden[0]['other_name'] === null && !empty($hidden[0]['other_hidden']), json_encode($hidden[0] ?? null));

    CmdbService::deleteRelationship($conn, $app, (int)$rel['id']);
    ok('removing it is recorded', ($rows($a)[0]['action'] ?? '') === 'removed', json_encode($rows($a)[0] ?? null));

    $GLOBALS['cmdb_history_source'] = 'assistant';
    $c = CmdbService::saveObject($conn, $app, ['name' => 'ZZ508-CHILD', 'class_id' => $classId, 'parent_id' => $a])['id']; $made[] = $c;
    unset($GLOBALS['cmdb_history_source']);
    ok('the assistant\'s CIs say so', ($rows($c)[0]['source'] ?? '') === 'assistant', json_encode($rows($c)[0] ?? null));

    CmdbService::deleteObject($conn, $app, $a);
    $h = $rows($a);
    ok('a delete writes one row with the class and how many descendants went', $h[0]['kind'] === 'deleted' && $h[0]['field'] === 'ZZ508 Server'
        && $h[0]['old'] === 'ZZ508-HOST-1' && $h[0]['new'] === '1', json_encode($h[0]));
    ok('...and the deleted CI\'s history is still there', in_array('created', $kinds($h), true) && in_array('property', $kinds($h), true));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    unset($GLOBALS['cmdb_history_source']);
    foreach (array_reverse($made) as $id) {
        try { CmdbService::deleteObject($conn, $app, $id); } catch (Throwable $e) { /* already gone */ }
    }
    if ($made) $conn->exec("DELETE FROM cmdb_object_history WHERE object_id IN (" . implode(',', array_map('intval', $made)) . ")");
    if ($classId) {
        $conn->prepare("DELETE FROM cmdb_class_properties WHERE class_id = ?")->execute([$classId]);
        $conn->prepare("DELETE FROM cmdb_classes WHERE id = ?")->execute([$classId]);
    }
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZ508%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
