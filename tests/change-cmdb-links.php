<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Linking configuration items to a change (GH #509).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/change-cmdb-links.php
 *
 * Through the real ChangesService and the change page's endpoint as a signed-in
 * analyst, over a ZZ509 class, three CIs and two changes removed at the end:
 *   - linking records the CI and an audit line; linking it twice is refused;
 *   - "could affect" is the linked CI's blast radius, without the linked CIs;
 *   - another open change on the same CI with an overlapping window is named,
 *     one with a window that does not overlap is not;
 *   - the CI page lists the changes it is linked to;
 *   - unlinking, deleting the change and deleting the CI leave no links behind;
 *   - the REST API links, unlinks and lists, with a throwaway key it removes.
 *
 * @wiki Change-Management-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/cmdb.php';
require_once __DIR__ . '/../includes/services/changes.php';
require_once __DIR__ . '/../includes/cmdb_impact.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nChanges: configuration items (GH #509)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes changes and CIs (and removes them).\n");
}
if (!ChangesService::ciLinksReady($conn)) { echo "  SKIP  run Database Verification first: no change_cmdb_objects\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$type = (int)$conn->query("SELECT id FROM cmdb_relationship_types WHERE is_active = 1 AND impact_direction IS NOT NULL AND impact_direction <> '' ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin || !$type) { echo "  SKIP  needs an administrator and an impact-carrying relationship type\n"; exit(0); }
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ Person');
$tenant = function_exists('getDefaultTenantId') ? (int)getDefaultTenantId($conn) : 1;
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zz509' . bin2hex(random_bytes(6));
$csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zz509";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (string $path, ?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};

$classId = 0; $made = []; $allCis = []; $changes = []; $keyId = 0;
try {
    $conn->prepare("INSERT INTO cmdb_classes (class_key, name, is_active) VALUES (?, 'ZZ509 Kit', 1)")->execute(['zz509_' . bin2hex(random_bytes(3))]);
    $classId = (int)$conn->lastInsertId();
    $mk = function (string $name) use ($conn, $ctx, $classId, &$made, &$allCis): int {
        return $allCis[] = $made[] = CmdbService::saveObject($conn, $ctx, ['name' => $name, 'class_id' => $classId])['id'];
    };
    $srv = $mk('ZZ509-SRV'); $app = $mk('ZZ509-APP'); $far = $mk('ZZ509-ELSEWHERE');
    // The server failing reaches the app.
    $dir = $conn->query("SELECT impact_direction FROM cmdb_relationship_types WHERE id = $type")->fetchColumn();
    $dir === CMDB_IMPACT_TO_FROM
        ? CmdbService::createRelationship($conn, $ctx, $app, ['to_object_id' => $srv, 'relationship_type_id' => $type])
        : CmdbService::createRelationship($conn, $ctx, $srv, ['to_object_id' => $app, 'relationship_type_id' => $type]);

    // A closure by reference, not fn(): an arrow function would add to a copy of $changes
    // and the clean-up below would find nothing to remove.
    $chg = function (string $title, string $from, string $to) use ($conn, $ctx, $tenant, &$changes): int {
        return $changes[] = ChangesService::createChange($conn, $ctx, $tenant, ['title' => $title, 'work_start_at' => $from, 'work_end_at' => $to]);
    };
    $a = $chg('ZZ509 patch the server', '2031-03-01 20:00', '2031-03-01 23:00');
    $b = $chg('ZZ509 move the server', '2031-03-01 22:00', '2031-03-02 01:00');   // overlaps $a
    $c = $chg('ZZ509 later work', '2031-04-01 20:00', '2031-04-01 21:00');        // does not

    $r = $http('change-management/change_cis.php', ['change_id' => $a, 'cmdb_object_id' => $srv, 'action' => 'link']);
    ok('the change page links a CI', !empty($r['success']) && array_column($r['cis'] ?? [], 'name') === ['ZZ509-SRV'], json_encode($r));
    $aff = array_map('intval', array_column($r['affected'] ?? [], 'id'));
    ok('...and says what else it could affect - the app, not the server itself', in_array($app, $aff, true) && !in_array($srv, $aff, true), json_encode($aff));
    $aud = $conn->prepare("SELECT COUNT(*) FROM change_audit WHERE change_id = ? AND field_name = 'Configuration item' AND new_value = 'ZZ509-SRV'");
    $aud->execute([$a]);
    ok('the link is in the change\'s audit', (int)$aud->fetchColumn() === 1);
    $again = $http('change-management/change_cis.php', ['change_id' => $a, 'cmdb_object_id' => $srv, 'action' => 'link']);
    ok('linking it twice is refused', empty($again['success']), json_encode($again));

    ChangesService::linkCi($conn, $ctx, $b, ['cmdb_object_id' => $srv]);
    ChangesService::linkCi($conn, $ctx, $c, ['cmdb_object_id' => $srv]);
    $p = ChangesService::ciPicture($conn, $ctx, $a);
    $ov = array_map('intval', array_column($p['overlaps'], 'id'));
    ok('an overlapping change on the same CI is named', in_array($b, $ov, true), json_encode($ov));
    ok('...one at another time is not', !in_array($c, $ov, true) && !in_array($a, $ov, true), json_encode($ov));

    $list = $http('cmdb/get_object_changes.php?id=' . $srv);
    $ids = array_map('intval', array_column($list['changes'] ?? [], 'id'));
    ok('the CI page lists its three changes', !array_diff([$a, $b, $c], $ids) && count($ids) === 3, json_encode($list));
    $none = $http('cmdb/get_object_changes.php?id=' . $far);
    ok('...and a CI with none lists none', ($none['success'] ?? false) && ($none['changes'] ?? null) === [], json_encode($none));

    // The REST API, with a throwaway key that can read and update changes.
    $key = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute(['ZZ509 key', substr($key, 0, 12), hash('sha256', $key), $admin, json_encode(['changes' => ['read', 'update'], 'cmdb_objects' => ['read']])]);
    $keyId = (int)$conn->lastInsertId();
    $rest = function (string $method, string $path, ?array $body = null) use ($url, $key): array {
        $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode($path));
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method,
              CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json']];
        if ($body !== null) $o[CURLOPT_POSTFIELDS] = json_encode($body);
        curl_setopt_array($ch, $o);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
    };
    [$st, $j] = $rest('GET', "/changes/$a/configuration-items");
    ok('REST: GET .../configuration-items gives the CIs, could_affect and overlapping changes', $st === 200
        && array_column($j['data']['configuration_items'] ?? [], 'name') === ['ZZ509-SRV']
        && in_array($app, array_map('intval', array_column($j['data']['could_affect'] ?? [], 'id')), true)
        && in_array($b, array_map('intval', array_column($j['data']['overlapping_changes'] ?? [], 'id')), true), json_encode($j));
    [$st, $j] = $rest('POST', "/changes/$a/configuration-items", ['cmdb_object_id' => $far]);
    [$st2] = $rest('POST', "/changes/$a/configuration-items", ['cmdb_object_id' => $far]);
    ok('REST: POST links (201), twice is 409', $st === 201 && ($j['data']['linked'] ?? false) === true && $st2 === 409, "$st $st2 " . json_encode($j));
    [$st, $j] = $rest('GET', "/changes/$a");
    ok('REST: GET /changes/{id} carries configuration_items', $st === 200 && array_column($j['data']['configuration_items'] ?? [], 'name') === ['ZZ509-ELSEWHERE', 'ZZ509-SRV'], json_encode($j['data']['configuration_items'] ?? $j));
    [$st] = $rest('DELETE', "/changes/$a/configuration-items/$far");
    [$st2] = $rest('DELETE', "/changes/$a/configuration-items/$far");
    ok('REST: DELETE unlinks, then 404', $st === 200 && $st2 === 404, "$st $st2");
    [$st, $j] = $rest('GET', "/cmdb/objects/$srv/changes");
    ok('REST: GET /cmdb/objects/{id}/changes is a plain list of its changes', $st === 200 && array_is_list($j['data'] ?? null)
        && !array_diff([$a, $b, $c], array_map('intval', array_column($j['data'], 'id'))), json_encode($j));
    [$st, $j] = $rest('GET', "/cmdb/objects/$srv/history");
    ok('REST: GET /cmdb/objects/{id}/history is a plain list too (not data.data)', $st === 200 && array_is_list($j['data'] ?? null) && isset($j['data'][0]['kind']), json_encode(array_slice($j['data'] ?? [], 0, 1)));

    $r = $http('change-management/change_cis.php', ['change_id' => $a, 'cmdb_object_id' => $srv, 'action' => 'unlink']);
    ok('unlinking removes it', !empty($r['success']) && ($r['cis'] ?? null) === [] && ($r['affected'] ?? null) === [], json_encode($r));

    ChangesService::deleteChange($conn, $ctx, $b);
    $changes = array_values(array_diff($changes, [$b]));
    ok('deleting a change removes its links', (int)$conn->query("SELECT COUNT(*) FROM change_cmdb_objects WHERE change_id = $b")->fetchColumn() === 0);
    CmdbService::deleteObject($conn, $ctx, $srv);
    $made = array_values(array_diff($made, [$srv]));
    ok('deleting a CI removes its links', (int)$conn->query("SELECT COUNT(*) FROM change_cmdb_objects WHERE cmdb_object_id = $srv")->fetchColumn() === 0);

} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($changes as $id) { try { ChangesService::deleteChange($conn, $ctx, $id); } catch (Throwable $e) {} }
    foreach (array_merge($changes, [$b ?? 0]) as $id) { if ($id) $conn->exec("DELETE FROM change_audit WHERE change_id = " . (int)$id); }
    foreach (array_reverse($made) as $id) { try { CmdbService::deleteObject($conn, $ctx, $id); } catch (Throwable $e) {} }
    if ($allCis) $conn->exec("DELETE FROM cmdb_object_history WHERE object_id IN (" . implode(',', array_map('intval', $allCis)) . ")");
    if ($keyId) { $conn->exec("DELETE FROM api_keys WHERE id = $keyId"); }
    if ($classId) $conn->prepare("DELETE FROM cmdb_classes WHERE id = ?")->execute([$classId]);
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZ509%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM changes WHERE title LIKE 'ZZ509%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
