<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. Writes ZZ566 analysts, roles, people and
   access services, and removes them in its finally block. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Access: four narrower permissions (GH #566, separation of duties).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/access-permissions-split.php
 *
 *   - "Manage access services and who has them" still means all four (no role changes on upgrade);
 *   - each "_high" grant includes low and medium; the plain ones never reach high;
 *   - configure: create and edit services (and see members); members: add and remove people;
 *   - through api/forms/access_services.php as each role: list opens for any; adding someone
 *     to a high service needs members_high; editing a high service needs configure_high;
 *     raising a medium service to high needs configure_high (nobody lowers the bar, then adds);
 *     Leavers stays with the full permission.
 *
 * @wiki Access-Services
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/access_services.php';
require_once __DIR__ . '/../includes/access_module.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

echo "\nAccess: four narrower permissions (GH #566)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "  SKIPPED - set FREEITSM_TEST_DATABASE.\n"; exit(0); }
if (!AccessServicesService::sensColReady($conn)) { echo "  SKIPPED - run Database Verification first.\n"; exit(0); }
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$tag = 'ZZ566' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['analysts' => [], 'roles' => [], 'services' => [], 'users' => [], 'teams' => [], 'sessions' => []];

// One non-administrator per role, with the Access module.
$analyst = function (string $name, array $caps) use ($conn, $tag, &$made) {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', ?, ?, 1, 0)")
         ->execute(["$tag$name", "$tag $name", "$tag.$name@example.invalid"]);
    $id = $made['analysts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'access')")->execute([$id]);
    if ($caps) {
        $conn->prepare("INSERT INTO rbac_roles (name, is_active) VALUES (?, 1)")->execute(["$tag $name"]);
        $role = $made['roles'][] = (int)$conn->lastInsertId();
        foreach ($caps as $c) $conn->prepare("INSERT INTO rbac_role_capabilities (role_id, capability_key) VALUES (?, ?)")->execute([$role, $c]);
        $conn->prepare("INSERT INTO rbac_analyst_roles (analyst_id, role_id) VALUES (?, ?)")->execute([$id, $role]);
    }
    return $id;
};
$api = function (int $who, string $q, ?array $post = null) use ($url, $sessDir, &$made) {
    $sid = 'zz566' . $who . bin2hex(random_bytes(4)); $csrf = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:0;csrf_token|s:64:"' . $csrf . '";');
    $made['sessions'][] = "$sessDir/sess_$sid";
    $ch = curl_init("$url/api/forms/access_services.php" . $q);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};

try {
    $full    = $analyst('full', ['access.services']);
    $cfg     = $analyst('cfg', ['access.services.configure']);
    $cfgHigh = $analyst('cfghigh', ['access.services.configure_high']);
    $mem     = $analyst('mem', ['access.members']);
    $memHigh = $analyst('memhigh', ['access.members_high']);
    $none    = $analyst('none', []);

    // ---- the rights ----
    $r = fn(int $a) => accessRights($conn, $a);
    ok('Manage access services and who has them = all four (no change on upgrade)', $r($full) === ['full' => true, 'configure' => true, 'configure_high' => true, 'members' => true, 'members_high' => true, 'any' => true, 'emergency' => false]);
    ok('configure (low/medium) does not reach high, and adds nobody', $r($cfg)['configure'] && !$r($cfg)['configure_high'] && !$r($cfg)['members']);
    ok('configure_high includes low and medium', $r($cfgHigh)['configure'] && $r($cfgHigh)['configure_high'] && !$r($cfgHigh)['members']);
    ok('members (low/medium) does not reach high, and configures nothing', $r($mem)['members'] && !$r($mem)['members_high'] && !$r($mem)['configure']);
    ok('members_high includes low and medium', $r($memHigh)['members'] && $r($memHigh)['members_high']);
    ok('none of them: nothing', !$r($none)['any']);
    ok('the sensitivity rule', accessMayChangeMembers($r($mem), 'medium') && !accessMayChangeMembers($r($mem), 'high') && accessMayConfigure($r($cfgHigh), 'high'));

    // ---- through the endpoint ----
    if ($url === '') { echo "  SKIP  HTTP checks (set FREEITSM_TEST_URL)\n"; }
    else {
        $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
        $team = $made['teams'][] = (int)$conn->lastInsertId();
        $mk = function (string $n, string $sens) use ($conn, $actor, $tenant, $team, $tag, &$made) {
            return $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag $n", 'tenant_id' => $tenant, 'sensitivity' => $sens,
                'groups' => [['method' => 'manual', 'label' => 'G', 'manual_team_id' => $team]]]);
        };
        $med = $mk('Shared drive', 'medium');
        $high = $mk('Payroll', 'high');
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.p@example.invalid", "$tag p", $tenant]);
        $p = $made['users'][] = (int)$conn->lastInsertId();

        ok('the list opens for a narrower grant', !empty($api($mem, '?action=list')['success']));
        ok('...and not for nobody', empty($api($none, '?action=list')['success']));
        $g = $api($mem, '', ['action' => 'grant', 'service_id' => $med, 'user_id' => $p]);
        ok('members: adds someone to a medium service', !empty($g['success']), $g);
        $g2 = $api($mem, '', ['action' => 'grant', 'service_id' => $high, 'user_id' => $p]);
        ok('...but not to a high one', empty($g2['success']) && ($g2['code'] ?? '') === 'forbidden', $g2);
        ok('members_high adds to a high one', !empty($api($memHigh, '', ['action' => 'grant', 'service_id' => $high, 'user_id' => $p])['success']));
        ok('configure cannot add people', empty($api($cfg, '', ['action' => 'grant', 'service_id' => $med, 'user_id' => $p])['success']));
        ok('configure sees who is in a service (read only)', !empty($api($cfg, '?action=members&id=' . $med)['success']));
        ok('configure edits a medium service', !empty($api($cfg, '', ['action' => 'save', 'id' => $med, 'description' => 'zz'])['success']));
        $raise = $api($cfg, '', ['action' => 'save', 'id' => $med, 'sensitivity' => 'high']);
        ok('...but cannot raise it to high', empty($raise['success']) && ($raise['code'] ?? '') === 'forbidden', $raise);
        ok('...nor edit a high one', empty($api($cfg, '', ['action' => 'save', 'id' => $high, 'description' => 'zz'])['success']));
        ok('...nor lower a high one to medium (then add themselves)', empty($api($cfg, '', ['action' => 'save', 'id' => $high, 'sensitivity' => 'medium'])['success'])
            && (string)$conn->query("SELECT sensitivity FROM access_services WHERE id = $high")->fetchColumn() === 'high');
        ok('configure_high edits a high one', !empty($api($cfgHigh, '', ['action' => 'save', 'id' => $high, 'description' => 'zz'])['success']));
        ok('members cannot edit a service', empty($api($mem, '', ['action' => 'save', 'id' => $med, 'description' => 'x'])['success']));
        ok('Leavers stays with the full permission', empty($api($mem, '?action=leavers')['success']) && !empty($api($full, '?action=leavers')['success']));
    }
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $tasks = $in($conn->query("SELECT task_id FROM access_changes WHERE service_id IN ($svcs) AND task_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    try { $conn->exec("DELETE FROM access_audit WHERE service_id IN ($svcs)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'access_service' AND entity_id IN ($svcs)");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    foreach (['task_history', 'task_comments'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE task_id IN ($tasks)"); } catch (Throwable $e) {} }
    try { $conn->exec("DELETE FROM notifications WHERE entity_type = 'task' AND entity_id IN ($tasks)"); } catch (Throwable $e) {}
    try { $conn->exec("DELETE FROM calendar_events WHERE task_id IN ($tasks)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM tasks WHERE id IN ($tasks)");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM teams WHERE id IN (" . $in($made['teams']) . ")");
    $conn->exec("DELETE FROM rbac_analyst_roles WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM rbac_role_capabilities WHERE role_id IN (" . $in($made['roles']) . ")");
    $conn->exec("DELETE FROM rbac_roles WHERE id IN (" . $in($made['roles']) . ")");
    $conn->exec("DELETE FROM analyst_modules WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM analysts WHERE id IN (" . $in($made['analysts']) . ")");
    foreach ($made['sessions'] as $f) @unlink($f);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM analysts WHERE username LIKE '$tag%') + (SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM rbac_roles WHERE name LIKE '$tag%')")->fetchColumn();
    ok('everything it made is gone again', $left === 0, $left);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
