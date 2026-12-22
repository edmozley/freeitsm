<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Logistics through the REST API (#554), over the real web server: list, create, read, change,
 * move through states (the lock and receipt hold), assets, links, acknowledge, track, the lookup
 * lists - and the permissions: a read-only key cannot write, a key without logistics cannot read.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/api-logistics.php
 *
 * Makes ZZ API keys, a ZZ asset and ZZ shipments; removes them all in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- " . substr($detail, 0, 400)) . "\n"; $ok ? $pass++ : $fail++; }
$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/logistics.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!LogisticsService::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }

$tag = 'ZZAL' . bin2hex(random_bytes(2));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tenant = getDefaultTenantId($conn);
$state = fn(string $m) => (int)$conn->query("SELECT id FROM logistics_states WHERE meaning = " . $conn->quote($m) . " AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
$rest = function (string $method, string $path, string $key, ?array $body = null) use ($base): array {
    [$p, $q] = array_pad(explode('?', $path, 2), 2, '');
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($p) . ($q !== '' ? '&' . $q : ''));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
          CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json']];
    if ($body !== null) $o[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
};
$keys = []; $made = ['shipments' => [], 'assets' => [], 'locations' => []];
$mkKey = function (string $name, array $perms) use ($conn, $admin, &$keys): string {
    $key = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute([$name, substr($key, 0, 12), hash('sha256', $key), $admin, json_encode($perms)]);
    $keys[] = (int)$conn->lastInsertId();
    return $key;
};

try {
    $full = $mkKey("$tag full", ['logistics' => ['read', 'create', 'update']]);
    $read = $mkKey("$tag read", ['logistics' => ['read']]);
    $none = $mkKey("$tag none", ['tickets' => ['read']]);
    $conn->prepare("INSERT INTO asset_locations (name, parent_id, tenant_id) VALUES (?, NULL, ?)")->execute(["$tag Office", $tenant]);
    $made['locations'][] = $loc = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO assets (hostname, tenant_id) VALUES (?, ?)")->execute(["$tag-LT1", $tenant]);
    $made['assets'][] = $asset = (int)$conn->lastInsertId();

    echo "Lists\n";
    [$st, $j] = $rest('GET', '/shipment-states', $read);
    check('GET /shipment-states lists the states with their meanings', $st === 200 && in_array('in_transit', array_column($j['data'] ?? [], 'meaning'), true), json_encode($j));
    [$st, $j] = $rest('GET', '/shipment-purposes', $read);
    check('GET /shipment-purposes', $st === 200 && is_array($j['data'] ?? null));
    [$st, $j] = $rest('GET', '/courier-services', $read);
    check('GET /courier-services', $st === 200 && is_array($j['data'] ?? null));

    echo "Create, read, change\n";
    [$st, $j] = $rest('POST', '/shipments', $read, ['direction' => 'out', 'title' => "$tag no"]);
    check('a read-only key cannot create (403)', $st === 403, json_encode($j));
    [$st, $j] = $rest('POST', '/shipments', $full, ['direction' => 'out', 'title' => "$tag one", 'to_type' => 'location', 'to_location_id' => $loc,
                                                     'tracking_ref' => "$tag-AWB", 'expected_date' => '2030-01-15']);
    $id = (int)($j['data']['id'] ?? 0);
    if ($id) $made['shipments'][] = $id;
    check('POST /shipments creates it (201), in Draft, with its reference', $st === 201 && ($j['data']['state']['meaning'] ?? '') === 'draft' && ($j['data']['reference'] ?? '') === 'SHP-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT), json_encode($j));
    [$st, $j] = $rest('POST', '/shipments', $full, ['direction' => 'sideways']);
    check('...and refuses a made-up direction (422)', $st === 422, json_encode($j));
    [$st, $j] = $rest('GET', "/shipments/$id", $read);
    check('GET /shipments/{id} has the To Location, assets, links and history', $st === 200 && ($j['data']['to']['id'] ?? 0) === $loc
        && is_array($j['data']['assets'] ?? null) && is_array($j['data']['links'] ?? null) && !empty($j['data']['history']), json_encode($j));
    [$st, $j] = $rest('GET', '/shipments/999999999', $read);
    check('an unknown shipment is 404', $st === 404);
    [$st, $j] = $rest('PATCH', "/shipments/$id", $full, ['notes' => "$tag changed"]);
    check('PATCH /shipments/{id} changes it', $st === 200 && ($j['data']['notes'] ?? '') === "$tag changed", json_encode($j));
    // TRAP: saveShipment() saves the whole form - a PATCH must not wipe what it does not name.
    check('...and keeps what it did not name (tracking reference, To, expected date)', ($j['data']['tracking_ref'] ?? '') === "$tag-AWB"
        && ($j['data']['to']['id'] ?? 0) === $loc && ($j['data']['expected_date'] ?? '') === '2030-01-15', json_encode($j['data'] ?? $j));
    [$st, $j] = $rest('PATCH', "/shipments/$id", $full, ['company_id' => $tenant]);
    check('...but not its company (422)', $st === 422);
    [$st, $j] = $rest('GET', "/shipments?q=$tag-AWB", $read);
    check('GET /shipments?q= finds it by tracking reference', $st === 200 && in_array($id, array_column($j['data'] ?? [], 'id'), true) && isset($j['meta']['total']), json_encode($j));
    [$st, $j] = $rest('GET', '/shipments?filter=nonsense', $read);
    check('...and refuses an unknown filter (400)', $st === 400);
    [$st, $j] = $rest('GET', "/shipments/track?ref=$tag-AWB", $read);
    check('GET /shipments/track finds it', $st === 200 && in_array($id, array_column($j['data']['shipments'] ?? [], 'id'), true), json_encode($j));

    echo "Assets and the rules\n";
    [$st, $j] = $rest('POST', "/shipments/$id/assets", $full, ['asset_ids' => [$asset]]);
    check('POST /shipments/{id}/assets adds the asset', $st === 200 && ($j['data']['asset_count'] ?? 0) === 1, json_encode($j));
    [$st, $j] = $rest('POST', "/shipments/$id/state", $full, ['state_id' => $state('in_transit')]);
    check('POST /shipments/{id}/state dispatches it', $st === 200 && ($j['data']['state']['meaning'] ?? '') === 'in_transit' && !empty($j['data']['dispatched_date']), json_encode($j));
    [$st, $j] = $rest('DELETE', "/shipments/$id/assets/$asset", $full);
    check('...after which an asset cannot be taken out (409)', $st === 409, json_encode($j));
    [$st, $j] = $rest('POST', "/shipments/$id/state", $full, ['state_id' => $state('cancelled')]);
    check('...nor the shipment cancelled (409, saying why)', $st === 409 && stripos(json_encode($j), 'exception') !== false, json_encode($j));
    [$st, $j] = $rest('POST', "/shipments/$id/state", $full, ['state_id' => $state('received')]);
    $locNow = (int)$conn->query("SELECT location_id FROM assets WHERE id = $asset")->fetchColumn();
    check('received moves the asset to the To Location', $st === 200 && $locNow === $loc, "location $locNow");
    [$st, $j] = $rest('POST', "/shipments/$id/acknowledge", $full);
    check('POST /shipments/{id}/acknowledge records it', $st === 200 && !empty($j['data']['acknowledged_at']), json_encode($j));

    echo "Links\n";
    $tk = (int)$conn->query("SELECT id FROM tickets WHERE deleted_datetime IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($tk) {
        [$st, $j] = $rest('POST', "/shipments/$id/links", $full, ['type' => 'ticket', 'entity_id' => $tk]);
        $link = array_values(array_filter($j['data']['links'] ?? [], fn($l) => $l['type'] === 'ticket' && $l['entity_id'] === $tk))[0]['id'] ?? 0;
        check('POST /shipments/{id}/links links a ticket', $st === 200 && $link > 0, json_encode($j));
        [$st, $j] = $rest('DELETE', "/shipments/$id/links/$link", $full);
        check('DELETE /shipments/{id}/links/{link_id} removes it', $st === 200 && !array_filter($j['data']['links'] ?? [], fn($l) => $l['id'] === $link));
    }
    [$st, $j] = $rest('POST', "/shipments/$id/links", $full, ['type' => 'domain', 'entity_id' => 1]);
    check('...and refuses a type that is not linkable (422)', $st === 422);

    echo "Permissions\n";
    [$st, $j] = $rest('GET', '/shipments', $none);
    check('a key without logistics cannot list shipments (403)', $st === 403, json_encode($j));
    [$st, $j] = $rest('POST', "/shipments/$id/state", $read, ['state_id' => $state('closed')]);
    check('a read-only key cannot move a shipment (403)', $st === 403);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($keys as $k) $conn->exec("DELETE FROM api_keys WHERE id = " . (int)$k);
    if ($made['shipments']) {
        $in = implode(',', array_map('intval', $made['shipments']));
        foreach (['logistics_audit', 'logistics_shipment_assets', 'logistics_shipment_links'] as $t) $conn->exec("DELETE FROM $t WHERE shipment_id IN ($in)");
        $conn->exec("DELETE FROM notifications WHERE entity_type = 'shipment' AND entity_id IN ($in)");
        $conn->exec("DELETE FROM logistics_shipments WHERE id IN ($in)");
    }
    foreach ($made['assets'] as $a) { $conn->exec("DELETE FROM asset_history WHERE asset_id = " . (int)$a); $conn->exec("DELETE FROM assets WHERE id = " . (int)$a); }
    foreach ($made['locations'] as $l) $conn->exec("DELETE FROM asset_locations WHERE id = " . (int)$l);
    $left = (int)$conn->query("SELECT COUNT(*) FROM logistics_shipments WHERE title LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM api_keys WHERE name LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM assets WHERE hostname LIKE '$tag%'")->fetchColumn();
    check('cleaned up - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
