<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * REST GET /network-diagrams/{id}?include_properties=true gives each CI's property
 * values only when the key may read that CI (api/v1/resources/network_mapper.php).
 *
 * A diagram holds one CI of the Default company and one of another (ZZ) company.
 *   - a key scoped to the Default company: its CI's properties come back, the other's
 *     do NOT (without the rule: both - every property of every CI on the diagram);
 *   - ...the other node is still on the diagram, by name (diagrams have no company);
 *   - an all-companies key gets both (positive control).
 *
 * ZZ company, class, CIs, diagram and keys; all removed in finally.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   php tests/api-network-diagram-properties-scope.php      (from the prtest folder)
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - $detail" : '') . "\n"; } }
$get = function (string $path, string $key, string $query = '') use ($base): array {
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($path) . $query);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key]]);
    $raw = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
};

$tag = 'zznp' . bin2hex(random_bytes(3));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$made = ['tenant' => 0, 'class' => 0, 'objects' => [], 'diagram' => 0, 'keys' => []];
try {
    $default = (int)getDefaultTenantId($conn);
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag other"]);
    $other = $made['tenant'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_classes (name) VALUES (?)")->execute(["$tag class"]);
    $class = $made['class'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_class_properties (class_id, property_key, label, property_type) VALUES (?, 'serial', 'Serial', 'text')")->execute([$class]);
    $prop = (int)$conn->lastInsertId();
    $ci = function (string $name, int $tenant, string $serial) use ($conn, $class, $prop, &$made): int {
        $conn->prepare("INSERT INTO cmdb_objects (class_id, name, tenant_id) VALUES (?, ?, ?)")->execute([$class, $name, $tenant]);
        $id = $made['objects'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO cmdb_object_properties (object_id, property_id, value_text) VALUES (?, ?, ?)")->execute([$id, $prop, $serial]);
        return $id;
    };
    $mine = $ci("$tag ours", $default, 'SERIAL-OURS');
    $theirs = $ci("$tag theirs", $other, 'SERIAL-THEIRS');
    $conn->prepare("INSERT INTO network_diagrams (title, created_datetime, updated_datetime) VALUES (?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute(["$tag diagram"]);
    $d = $made['diagram'] = (int)$conn->lastInsertId();
    foreach ([$mine, $theirs] as $i => $oid) $conn->prepare("INSERT INTO network_diagram_nodes (diagram_id, cmdb_object_id, x, y) VALUES (?, ?, ?, 0)")->execute([$d, $oid, $i * 100]);

    $key = function (?array $companies) use ($conn, $admin, &$made): string {
        $k = 'fitsm_' . bin2hex(random_bytes(24));
        $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
             ->execute(['ZZ np key', substr($k, 0, 12), hash('sha256', $k), $admin, json_encode(['network_diagrams' => ['read']]), $companies === null ? null : json_encode($companies)]);
        $made['keys'][] = (int)$conn->lastInsertId();
        return $k;
    };
    $serials = function (array $body): array {
        $out = [];
        foreach (($body['data']['nodes'] ?? []) as $n) {
            $v = null;
            foreach (($n['object']['properties'] ?? []) as $p) if (($p['property_key'] ?? '') === 'serial') $v = $p['value'];
            $out[$n['object']['name']] = $v;
        }
        return $out;
    };

    [$s, $b] = $get("network-diagrams/$d", $key([$default]), '&include_properties=true');
    $got = $serials($b);
    check('a Default-company key: its own CI\'s properties come back', $s === 200 && ($got["$tag ours"] ?? null) === 'SERIAL-OURS', "status $s " . json_encode($got));
    check('...the other company\'s CI\'s do NOT (without the rule: SERIAL-THEIRS)', array_key_exists("$tag theirs", $got) && $got["$tag theirs"] === null, json_encode($got));
    check('...but that node is still on the diagram, by name', array_key_exists("$tag theirs", $got));
    [$s, $b] = $get("network-diagrams/$d", $key(null), '&include_properties=true');
    $got = $serials($b);
    check('POSITIVE CONTROL: an all-companies key gets both', ($got["$tag ours"] ?? null) === 'SERIAL-OURS' && ($got["$tag theirs"] ?? null) === 'SERIAL-THEIRS', json_encode($got));
} catch (Throwable $e) {
    check('the checks ran: ' . $e->getMessage(), false);
} finally {
    foreach ($made['keys'] as $id) $conn->prepare("DELETE FROM api_keys WHERE id = ?")->execute([$id]);
    if ($made['diagram']) { $conn->prepare("DELETE FROM network_diagram_nodes WHERE diagram_id = ?")->execute([$made['diagram']]); $conn->prepare("DELETE FROM network_diagrams WHERE id = ?")->execute([$made['diagram']]); }
    foreach ($made['objects'] as $id) { $conn->prepare("DELETE FROM cmdb_object_properties WHERE object_id = ?")->execute([$id]); $conn->prepare("DELETE FROM cmdb_objects WHERE id = ?")->execute([$id]); }
    if ($made['class']) { $conn->prepare("DELETE FROM cmdb_class_properties WHERE class_id = ?")->execute([$made['class']]); $conn->prepare("DELETE FROM cmdb_classes WHERE id = ?")->execute([$made['class']]); }
    if ($made['tenant']) $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$made['tenant']]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
