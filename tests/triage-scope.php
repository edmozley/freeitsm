<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * The triage queue (api/tickets/get_triage.php, resolve_triage.php) - tickets with no
 * company yet, which belong to the Default company.
 *
 *   - an analyst who cannot reach the Default company neither sees the queue nor files a
 *     ticket out of it into their own company (without the rule: both);
 *   - an analyst who can reach it, but is not an administrator, files a ticket into an
 *     existing company - and cannot create a company or map a domain (without the rule:
 *     both, and the mapping routes that domain's future mail to them);
 *   - an administrator can do all of it (positive control).
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/triage-scope.php      (from the prtest folder)
 * Everything it makes is tagged zztr and removed in finally.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($sessDir === '') { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

$tag = 'zztr' . bin2hex(random_bytes(3));
$made = ['tenants' => [], 'analysts' => [], 'tickets' => [], 'files' => []];
$csrf = bin2hex(random_bytes(16));
$call = function (int $aid, string $path, ?array $json = null) use ($base, $sessDir, $csrf, &$made): array {
    $sid = 'zztr' . bin2hex(random_bytes(10));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $aid . ';' . CSRF_SESSION_KEY . '|s:32:"' . $csrf . '";');
    $made['files'][] = "$sessDir/sess_$sid";
    $ch = curl_init("$base/$path");
    $h = ["Cookie: PHPSESSID=$sid", "X-CSRF-Token: $csrf", 'Content-Type: application/json', 'Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST)];
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $h];
    if ($json !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($json); }
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$tenantOf = fn(int $tid) => $conn->query("SELECT tenant_id FROM tickets WHERE id = $tid")->fetchColumn();

try {
    $default = (int)getDefaultTenantId($conn);
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag client"]);
    $client = $made['tenants'][] = (int)$conn->lastInsertId();
    $analyst = function (string $n, int $admin, int $allTenants, array $tenants) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, 'x', ?, ?, 1, ?, 1, ?)")
             ->execute([$tag . $n, "ZZ $n", "$tag.$n@example.invalid", $admin, $allTenants]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        foreach ($tenants as $t) $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$id, $t]);
        return $id;
    };
    $clientOnly = $analyst('clientonly', 0, 0, [$client]);
    $desk = $analyst('desk', 0, 1, []);
    $admin = $analyst('admin', 1, 1, []);
    $ticket = function (string $subject) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, priority_id, created_datetime, updated_datetime, tenant_id)
            VALUES (?, ?, (SELECT id FROM ticket_statuses WHERE is_active = 1 ORDER BY is_default DESC, id LIMIT 1),
                    (SELECT id FROM ticket_priorities WHERE is_active = 1 ORDER BY is_default DESC, id LIMIT 1), UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL)")
             ->execute(['ZZTR-' . bin2hex(random_bytes(3)), $subject]);
        $id = $made['tickets'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO emails (ticket_id, subject, from_address, direction, is_initial, received_datetime) VALUES (?, ?, ?, 'Inbound', 1, UTC_TIMESTAMP())")
             ->execute([$id, $subject, "someone@$tag-corp.test"]);
        return $id;
    };
    $t1 = $ticket("$tag unrouted one");
    $t2 = $ticket("$tag unrouted two");

    echo "\nAn analyst who cannot reach the Default company\n" . str_repeat('=', 60) . "\n";
    $q = $call($clientOnly, 'api/tickets/get_triage.php');
    check('does not see the queue (without the rule: listed)', !str_contains(json_encode($q), "$tag unrouted"), json_encode($q));
    $r = $call($clientOnly, 'api/tickets/resolve_triage.php', ['ticket_id' => $t1, 'tenant_id' => $client]);
    check('...nor file a ticket out of it into their own company (without the rule: filed)', empty($r['success']) && $tenantOf($t1) === null, json_encode($r));

    echo "\nA non-administrator who can reach it\n" . str_repeat('=', 60) . "\n";
    $r = $call($desk, 'api/tickets/resolve_triage.php', ['ticket_id' => $t1, 'tenant_id' => 0, 'new_company_name' => "$tag made by desk"]);
    $madeCo = (int)$conn->query("SELECT COUNT(*) FROM tenants WHERE name = " . $conn->quote("$tag made by desk"))->fetchColumn();
    check('cannot create a company (without the rule: created)', empty($r['success']) && $madeCo === 0, json_encode($r));
    $r = $call($desk, 'api/tickets/resolve_triage.php', ['ticket_id' => $t1, 'tenant_id' => $client, 'domain' => "$tag-corp.test", 'map_domain' => true]);
    $mapped = (int)$conn->query("SELECT COUNT(*) FROM tenant_domains WHERE domain = " . $conn->quote("$tag-corp.test"))->fetchColumn();
    check('...nor map the sender\'s domain, which would route its future mail (without the rule: mapped)', empty($r['success']) && $mapped === 0 && $tenantOf($t2) === null, json_encode($r));
    $r = $call($desk, 'api/tickets/resolve_triage.php', ['ticket_id' => $t1, 'tenant_id' => $client]);
    check('...but files the ticket into an existing company, as before', !empty($r['success']) && (int)$tenantOf($t1) === $client, json_encode($r));

    echo "\nAn administrator\n" . str_repeat('=', 60) . "\n";
    $r = $call($admin, 'api/tickets/resolve_triage.php', ['ticket_id' => $t2, 'tenant_id' => 0, 'new_company_name' => "$tag made by admin", 'domain' => "$tag-corp.test", 'map_domain' => true]);
    if (!empty($r['tenant_id'])) $made['tenants'][] = (int)$r['tenant_id'];
    check('POSITIVE CONTROL: creates the company, maps the domain and files the ticket', !empty($r['success']) && !empty($r['created_company']) && !empty($r['domain_mapped']) && (int)$tenantOf($t2) === (int)($r['tenant_id'] ?? -1), json_encode($r));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['files'] as $f) @unlink($f);
    foreach ($made['tickets'] as $id) {
        $conn->prepare("DELETE FROM emails WHERE ticket_id = ?")->execute([$id]);
        foreach (['ticket_audit', 'tasks'] as $tb) { try { $conn->prepare("DELETE FROM $tb WHERE ticket_id = ?")->execute([$id]); } catch (Throwable $e) {} }
        $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$id]);
    }
    $conn->prepare("DELETE FROM tenant_domains WHERE domain = ?")->execute(["$tag-corp.test"]);
    foreach ($conn->query("SELECT id FROM tenants WHERE name LIKE " . $conn->quote("$tag%"))->fetchAll(PDO::FETCH_COLUMN) as $id) $made['tenants'][] = (int)$id;
    foreach ($made['analysts'] as $id) {
        foreach (['analyst_tenant_access', 'analyst_sessions'] as $tb) $conn->prepare("DELETE FROM $tb WHERE analyst_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    }
    foreach (array_unique($made['tenants']) as $id) $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
