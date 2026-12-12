<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Access module (Access-Module-Design, stage 1): access services moved out of
 * Forms -> Settings with nothing lost.
 *
 *   - PERMISSIONS: 'access.services' belongs to the Access module; the old key
 *     'forms.access_services' still resolves to it (alias, before Database Verification);
 *     accessModuleUpgrade() rewrites a role holding the old key, gives it to a role holding
 *     the Forms umbrella, leaves a role with neither alone (control), and gives the Access
 *     module - at the same level - to a restricted analyst or team who manages services,
 *     never to one who does not (control)
 *   - DATA: a service with a member reads the same through the endpoint (list and members)
 *   - GATES: the form designer's "Give access to" list still works from Forms alone;
 *     managing services needs the Access module; the page sends someone without the
 *     permission to Help
 *   - the old address forwards, ?service= and all; the help page says where things went
 *
 * ZZ fixtures (roles, analysts, a team, a person, a service), all removed afterwards; the
 * upgrade marker is put back exactly as it was.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *     php tests/access-module-move.php
 *
 * @wiki Access-Module-Design
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/rbac.php';
require_once 'includes/service_context.php';
require_once 'includes/services/access_services.php';
require_once 'includes/access_module.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}

echo "\nAccess module: access services moved with nothing lost\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
}
if (!AccessServicesService::ready($conn)) exit("Run Database Verification first.\n");
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$tag = 'ZZacc' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$made = ['roles' => [], 'analysts' => [], 'teams' => [], 'users' => [], 'services' => []];
$sessions = [];
$marker = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
$marker->execute([ACCESS_MODULE_UPGRADE_MARKER]);
$markerWas = $marker->fetchColumn();

try {
    echo "\nPermissions\n";
    $reg = capRegistry();
    ok("'access.services' belongs to the Access module", ($reg['access.services']['module'] ?? '') === 'access');
    ok("'access.manage' is Access's umbrella", !empty($reg['access.manage']['umbrella']) && $reg['access.manage']['module'] === 'access');
    ok("the old key is no capability of its own, and resolves to the new one", !isset($reg['forms.access_services']) && capFromKey('forms.access_services') === 'access.services');
    ok('every capability is claimed by exactly one manifest', capSelfCheck() === [], capSelfCheck());

    // Fixtures for the upgrade.
    $role = function (string $n, array $caps) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO rbac_roles (name, is_active) VALUES (?, 1)")->execute(["$tag $n"]);
        $id = $made['roles'][] = (int)$conn->lastInsertId();
        foreach ($caps as $c) $conn->prepare("INSERT INTO rbac_role_capabilities (role_id, capability_key) VALUES (?, ?)")->execute([$id, $c]);
        return $id;
    };
    $rOld   = $role('old key', ['forms.access_services']);
    $rUmb   = $role('forms umbrella', ['forms.manage']);
    $rOther = $role('layout only', ['forms.layout']);
    $analyst = function (string $n, ?int $roleId) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, can_access_all_modules) VALUES (?, 'x', ?, ?, 1, 0)")
             ->execute(["$tag.$n", "$tag $n", "$tag.$n@example.invalid"]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, 'forms', 'read')")->execute([$id]);
        if ($roleId) $conn->prepare("INSERT INTO rbac_analyst_roles (analyst_id, role_id) VALUES (?, ?)")->execute([$id, $roleId]);
        return $id;
    };
    $aManager = $analyst('manager', $rOld);
    $aDesigner = $analyst('designer', $rOther);
    $conn->prepare("INSERT INTO teams (name, is_active, can_access_all_modules) VALUES (?, 1, 0)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO team_modules (team_id, module_key, access_level) VALUES (?, 'forms', 'full')")->execute([$team]);
    $conn->prepare("INSERT INTO rbac_team_roles (team_id, role_id) VALUES (?, ?)")->execute([$team, $rUmb]);

    ok('before the upgrade, the old grant already works (the alias)', analystHasCapability($conn, $aManager, Cap::ACCESS_SERVICES));

    $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([ACCESS_MODULE_UPGRADE_MARKER]);
    $lines = accessModuleUpgrade($conn);
    $caps = function (int $r) use ($conn): array {
        $s = $conn->prepare("SELECT capability_key FROM rbac_role_capabilities WHERE role_id = ? ORDER BY capability_key");
        $s->execute([$r]);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    };
    ok('a role with the old key now holds the new one, and the old key is gone', $caps($rOld) === ['access.services'], $caps($rOld));
    ok('a role with the Forms umbrella is given it', in_array('access.services', $caps($rUmb), true) && in_array('forms.manage', $caps($rUmb), true), $caps($rUmb));
    ok('a role with neither is left alone (control)', $caps($rOther) === ['forms.layout'], $caps($rOther));
    $mod = function (string $t, string $col, int $id) use ($conn) {
        $s = $conn->prepare("SELECT access_level FROM $t WHERE $col = ? AND module_key = 'access'");
        $s->execute([$id]);
        return $s->fetchColumn();
    };
    ok('a restricted analyst who manages services gets the Access module at the same level', $mod('analyst_modules', 'analyst_id', $aManager) === 'read');
    ok('a restricted analyst who does not is not given it (control)', $mod('analyst_modules', 'analyst_id', $aDesigner) === false);
    ok('a restricted team holding the Forms umbrella gets it too', $mod('team_modules', 'team_id', $team) === 'full');
    ok('the upgrade says what it did', (bool)array_filter($lines, fn($l) => str_contains($l, 'Access')), $lines);
    ok('it runs once: a second call does nothing', accessModuleUpgrade($conn) === []);

    echo "\nThe data reads the same\n";
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.pat@example.invalid", "$tag Pat", $tenant]);
    $person = $made['users'][] = (int)$conn->lastInsertId();
    $actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
    $svc = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Finance share", 'tenant_id' => $tenant,
        'groups' => [['method' => 'manual', 'label' => 'FINANCE on FS01', 'manual_team_id' => $team]]]);
    $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_by_analyst_id, granted_datetime) VALUES (?, ?, 'active', 'analyst', ?, UTC_TIMESTAMP())")
         ->execute([$svc, $person, $admin]);

    if ($url === '') {
        echo "  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        $as = function (int $analystId, string $path, bool $follow = false) use ($url, $sessDir, &$sessions): array {
            if (!isset($sessions[$analystId])) {
                $sid = 'zzaccm' . bin2hex(random_bytes(6));
                file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analystId . ';analyst_name|s:2:"zz";csrf_token|s:64:"' . str_repeat('a', 64) . '";');
                $sessions[$analystId] = $sid;
            }
            $ch = curl_init("$url/$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sessions[$analystId], CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => $follow]);
            $body = (string)curl_exec($ch);
            $info = [curl_getinfo($ch, CURLINFO_HTTP_CODE), (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
            curl_close($ch);
            return [$info[0], $info[1], $body];
        };
        [, , $b] = $as($admin, 'api/forms/access_services.php?action=list');
        $d = json_decode($b, true) ?: [];
        $row = array_values(array_filter($d['services'] ?? [], fn($s) => (int)$s['id'] === $svc))[0] ?? null;
        ok('the service is on the list, with its member', $row && $row['name'] === "$tag Finance share" && (int)$row['member_count'] === 1, $row ?? $b);
        [, , $b] = $as($admin, "api/forms/access_services.php?action=members&id=$svc");
        ok('...and the member is in its members window', str_contains($b, "$tag Pat"), substr($b, 0, 200));
        [$code, , $b] = $as($admin, 'access/');
        ok('the Access page draws the services screen', $code === 200 && str_contains($b, 'id="asRows"') && str_contains($b, 'access-header') && !str_contains($b, 'asMembersModal'));

        echo "\nGates\n";
        // A Forms-only analyst without the permission: the designer's list works, managing does not.
        [, , $b] = $as($aDesigner, 'api/forms/access_services.php?action=options');
        ok('the form designer\'s "Give access to" list works from Forms alone', (json_decode($b, true)['success'] ?? null) === true, substr($b, 0, 200));
        [, , $b] = $as($aDesigner, 'api/forms/access_services.php?action=list');
        ok('...but managing services is refused without the Access module', (json_decode($b, true)['success'] ?? true) === false, substr($b, 0, 200));
        // Access module but not the permission: the page sends them to Help.
        $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, 'access', 'full')")->execute([$aDesigner]);
        [$code, $to] = $as($aDesigner, 'access/');
        ok('the Access module without the permission lands on Help', $code === 302 && str_ends_with($to, 'access/help.php'), "$code $to");
        [$code, $to] = $as($aManager, 'access/');
        ok('...and with it, on the services (control)', $code === 200, "$code $to");

        echo "\nThe old address and the help\n";
        [$code, $to] = $as($admin, "forms/settings/?tab=access_services&service=$svc");
        ok('Forms -> Settings -> Access services forwards, to the service\'s own page', $code === 302 && str_ends_with($to, "access/service.php?id=$svc"), "$code $to");
        [$code, $to] = $as($admin, "access/?service=$svc");
        ok('an old access/?service= link opens the service page', $code === 302 && str_ends_with($to, "service.php?id=$svc"), "$code $to");
        [$code, , $b] = $as($admin, "access/service.php?id=$svc");
        ok('the service page draws its tabs and the shared editor', $code === 200 && str_contains($b, 'data-tab="members"') && str_contains($b, 'data-tab="changes"')
            && str_contains($b, 'id="asEditModal"') && str_contains($b, 'data-pane="details"') && str_contains($b, "ACCESS_SERVICE_ID = $svc")
            && !str_contains($b, 'class="modal" id="asEditModal"'));
        [$code, , $b] = $as($admin, 'access/service.php?new=1');
        ok('New is a page: the editor alone, no tabs', $code === 200 && str_contains($b, 'ACCESS_NEW = true') && str_contains($b, 'id="asName"'));
        [$code, , $b] = $as($admin, 'access/');
        ok('the list has no editor of its own - New and Edit open the page', $code === 200 && !str_contains($b, 'id="asEditModal"') && str_contains($b, 'service.php?new=1'));
        [$code, , $b] = $as($admin, 'access/help.php');
        ok('the help says where things went', $code === 200 && str_contains($b, 'Moved here from Forms'));
    }
} finally {
    foreach ($sessions as $sid) @unlink("$sessDir/sess_$sid");
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $an = $in($made['analysts']);
    $conn->exec("DELETE FROM rbac_analyst_roles WHERE analyst_id IN ($an)");
    $conn->exec("DELETE FROM analyst_modules WHERE analyst_id IN ($an)");
    $conn->exec("DELETE FROM analysts WHERE id IN ($an)");
    $tm = $in($made['teams']);
    $conn->exec("DELETE FROM rbac_team_roles WHERE team_id IN ($tm)");
    $conn->exec("DELETE FROM team_modules WHERE team_id IN ($tm)");
    $conn->exec("DELETE FROM teams WHERE id IN ($tm)");
    $rl = $in($made['roles']);
    $conn->exec("DELETE FROM rbac_role_capabilities WHERE role_id IN ($rl)");
    $conn->exec("DELETE FROM rbac_roles WHERE id IN ($rl)");
    // The marker exactly as it was.
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([ACCESS_MODULE_UPGRADE_MARKER]);
    if ($markerWas !== false) {
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([ACCESS_MODULE_UPGRADE_MARKER, $markerWas]);
    }
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM analysts WHERE username LIKE '$tag%') + (SELECT COUNT(*) FROM rbac_roles WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%')")->fetchColumn();
    ok('cleaned up, marker restored', $left === 0, $left);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
