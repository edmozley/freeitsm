<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #523 stages 2-3: "If these failed" - several CIs at once - on the CI page's endpoint,
 * in the REST API, and in a change's "could affect".
 *
 *   FREEITSM_TEST_DATABASE=<db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/cmdb-impact-scenario.php
 *
 * SERVER-A is powered by UPS-A and UPS-B (a relationship type marked redundant supply).
 * Proves: get_object_impact.php?id=UPS-A&also=UPS-B grades SERVER-A affected and names
 * UPS-B as the other CI; an id this analyst cannot see is refused (not quietly ignored);
 * GET /cmdb/impact?objects= gives the same, 422 without objects; a change linked to both
 * UPSs shows SERVER-A affected (the union of the two single failures would only say
 * "redundancy reduced"). ZZSC CIs, the type, the change and the key are removed at the end.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/cmdb_impact.php';
require_once __DIR__ . '/../includes/services/cmdb.php';
require_once __DIR__ . '/../includes/services/changes.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (getenv('FREEITSM_TEST_DATABASE') !== $conn->query('SELECT DATABASE()')->fetchColumn()) { echo "SKIPPED: set FREEITSM_TEST_DATABASE.\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($url === '') { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'Administrator');
$cis = []; $typeId = 0; $changeId = 0; $keyId = 0; $sessFile = null;

try {
    $classId = (int)$conn->query("SELECT c.id FROM cmdb_classes c WHERE c.is_active = 1 AND NOT EXISTS (SELECT 1 FROM cmdb_class_properties p
        WHERE p.class_id = c.id AND p.is_required = 1) ORDER BY c.id LIMIT 1")->fetchColumn();
    foreach (['UPS-A', 'UPS-B', 'SERVER-A'] as $n) {
        $cis[$n] = (int)CmdbService::saveObject($conn, $ctx, ['name' => "ZZSC $n", 'class_id' => $classId])['id'];
    }
    $conn->prepare("INSERT INTO cmdb_relationship_types (verb, inverse_verb, impact_direction, redundancy, is_active) VALUES (?, ?, 'to_from', 'supply', 1)")
         ->execute(['ZZSC is powered by ' . bin2hex(random_bytes(2)), 'ZZSC powers ' . bin2hex(random_bytes(2))]);
    $typeId = (int)$conn->lastInsertId();
    foreach (['UPS-A', 'UPS-B'] as $u) {
        CmdbService::createRelationship($conn, $ctx, $cis['SERVER-A'], ['to_object_id' => $cis[$u], 'relationship_type_id' => $typeId]);
    }
    $gradeOf = fn(array $nodes, int $id) => (array_values(array_filter($nodes, fn($n) => (int)$n['id'] === $id))[0]['grade'] ?? null);

    // ---- The CI page's endpoint ----
    $sid = 'zz523' . bin2hex(random_bytes(8));
    file_put_contents($sessFile = "$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';');
    $get = function (string $path) use ($url, $sid): array {
        $ch = curl_init("$url/api/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };
    $one = $get('cmdb/get_object_impact.php?id=' . $cis['UPS-A']);
    ok('one UPS: SERVER-A has redundancy reduced', $gradeOf($one['blast_radius']['nodes'] ?? [], $cis['SERVER-A']) === 'redundancy_reduced', json_encode($one['blast_radius']['nodes'] ?? $one));
    $two = $get('cmdb/get_object_impact.php?id=' . $cis['UPS-A'] . '&also=' . $cis['UPS-B']);
    ok('🔴 also=UPS-B: SERVER-A is affected', $gradeOf($two['blast_radius']['nodes'] ?? [], $cis['SERVER-A']) === 'affected', json_encode($two));
    ok('...and the other CI is named for the panel', array_column($two['also'] ?? [], 'name') === ['ZZSC UPS-B']);
    $bad = $get('cmdb/get_object_impact.php?id=' . $cis['UPS-A'] . '&also=999999999');
    ok('🔴 an id that cannot be read is refused, not quietly dropped', ($bad['success'] ?? null) === false, json_encode($bad));

    // ---- REST ----
    $key = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute(['ZZSC key', substr($key, 0, 12), hash('sha256', $key), $admin, json_encode(['cmdb_objects' => ['read']])]);
    $keyId = (int)$conn->lastInsertId();
    $rest = function (string $path, string $query) use ($url, $key): array {
        $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode($path) . ($query !== '' ? '&' . $query : ''));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key]]);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
    };
    [$code, $r] = $rest('/cmdb/impact', 'objects=' . $cis['UPS-A'] . ',' . $cis['UPS-B']);
    $nodes = $r['data']['blast_radius'] ?? [];
    ok('🔴 REST GET /cmdb/impact?objects=UPS-A,UPS-B: SERVER-A affected', $code === 200 && $gradeOf($nodes, $cis['SERVER-A']) === 'affected', $code . ' ' . json_encode($r));
    ok('...listing both objects', count($r['data']['objects'] ?? []) === 2);
    [$code] = $rest('/cmdb/impact', '');
    ok('REST without objects: 422', $code === 422, (string)$code);

    // ---- A change on both UPSs ----
    $changeId = ChangesService::createChange($conn, $ctx, getDefaultTenantId($conn), ['title' => 'ZZSC replace both UPS batteries']);
    foreach (['UPS-A', 'UPS-B'] as $u) ChangesService::linkCi($conn, $ctx, $changeId, ['cmdb_object_id' => $cis[$u]]);
    $pic = ChangesService::ciPicture($conn, $ctx, $changeId);
    $srv = array_values(array_filter($pic['affected'], fn($a) => (int)$a['id'] === $cis['SERVER-A']))[0] ?? null;
    ok('🔴 a change on both UPSs: SERVER-A could be affected (the combined walk, not the union)', $srv && $srv['grade'] === 'affected', json_encode($pic['affected']));
    ok('...and the linked UPSs themselves are not listed', !array_filter($pic['affected'], fn($a) => in_array((int)$a['id'], [$cis['UPS-A'], $cis['UPS-B']], true)));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($sessFile) @unlink($sessFile);
    if ($keyId) $conn->exec("DELETE FROM api_keys WHERE id = $keyId");
    if ($changeId) { try { ChangesService::deleteChange($conn, $ctx, $changeId); } catch (Throwable $e) {} }
    foreach ($cis as $id) { try { CmdbService::deleteObject($conn, $ctx, $id); } catch (Throwable $e) {} }
    if ($typeId) $conn->exec("DELETE FROM cmdb_relationship_types WHERE id = $typeId");
    $left = (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZSC %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM changes WHERE title LIKE 'ZZSC %'")->fetchColumn();
    ok('nothing left behind', $left === 0);
}

echo str_repeat('-', 72) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
