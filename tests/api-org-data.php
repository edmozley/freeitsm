<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * REST API: organisational data - departments, teams and locations - through real HTTP.
 * (Enterprise readiness: a migration brings its departments, teams and sites with it;
 * before this they could only be typed into the screens.)
 *
 *   FREEITSM_TEST_DATABASE=<db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/api-org-data.php
 *
 * Proves, each refusal beside a positive control:
 *  - departments: create (201), a taken name in any case is 409 with existing_id, no name
 *    422, PATCH changes only what is sent, refused sensitivity writes leave no partial
 *    change behind, PUT .../teams sets the whole list and refuses an unknown team without
 *    changing it, ?name= finds one; a key for some companies, or whose
 *    analyst may not manage departments, cannot write (403);
 *  - teams: create, 409 on a taken name, PATCH, ?name= / ?active=, department_ids; only an
 *    administrator key for all companies writes;
 *  - locations, per company: made in the key's default company or company_id; a key for one
 *    company works only there (another company's location is 404, the same as unknown) and
 *    cannot use another company's location as a parent; a move into its own subtree is 422;
 *    company_id on PATCH is 422; SHARED: only a key for all companies makes or changes one,
 *    every company sees it and may build under it, and unsharing with a shared child is 409;
 *    ?name= and ?parent_id= on the list.
 * Everything is ZZ-named and removed in finally: locations, teams, departments, keys, and
 * the second company.
 *
 * @wiki REST-API-Organisation
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$dbName = $conn->query('SELECT DATABASE()')->fetchColumn();
$base = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: getenv('FREEITSM_BASE_URL')), '/');
if (getenv('FREEITSM_TEST_DATABASE') !== $dbName || $base === '') {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE (this database is $dbName) and FREEITSM_TEST_URL to the install that uses it.\n";
    exit(0);
}
$sharedReady = true;
try { $conn->query("SELECT is_shared FROM asset_locations LIMIT 0"); } catch (Throwable $e) { $sharedReady = false; }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 AND can_access_all_tenants = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin) { echo "SKIPPED: no active administrator with access to every company.\n"; exit(0); }
// Someone who is not an administrator and may not manage departments or locations.
$plain = 0;
foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $a) {
    if (!analystHasCapability($conn, (int)$a, Cap::TICKETS_DEPARTMENTS) && !analystHasCapability($conn, (int)$a, Cap::ASSETS_LOCATIONS)) { $plain = (int)$a; break; }
}
$defaultId = (int)$conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn();

$tag = 'zzorg' . bin2hex(random_bytes(3));
$keyIds = []; $companyB = 0;
$newKey = function (string $name, int $analyst, array $perms, ?array $companies) use ($conn, &$keyIds): string {
    $raw = 'zzk_' . bin2hex(random_bytes(20));
    $conn->prepare("INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, active) VALUES (?, ?, ?, ?, ?, ?, 1)")
         ->execute(["zz $name", substr($raw, 0, 12), hash('sha256', $raw), $analyst, json_encode($perms), $companies === null ? null : json_encode($companies)]);
    $keyIds[] = (int)$conn->lastInsertId();
    return $raw;
};
$call = function (string $key, string $method, string $path, ?array $body = null) use ($base): array {
    $ch = curl_init("$base/api/v1$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => array_merge(["Authorization: Bearer $key"], $body !== null ? ['Content-Type: application/json'] : [])]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $out = curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string)$out, true) ?: ['raw' => $out]];
};
$j = function ($c, $r): string { return "$c " . substr(json_encode($r), 0, 300); };

$perms = ['reference' => ['read'], 'departments' => ['create', 'update'], 'teams' => ['create', 'update'], 'asset_locations' => ['create', 'update']];
try {
    // A ZZ second company, so the install is multi-company for this run.
    $conn->prepare("INSERT INTO tenants (name, is_default, is_active) VALUES (?, 0, 1)")->execute(["ZZ $tag Beta"]);
    $companyB = (int)$conn->lastInsertId();

    $full  = $newKey('org admin', $admin, $perms, null);
    $keyB  = $newKey('org company B', $admin, $perms, [$companyB]);
    $keyNo = $plain ? $newKey('org plain', $plain, $perms, null) : '';

    // ---------------------------------------------------------------- departments
    echo "Departments\n";
    [$c, $r] = $call($full, 'POST', '/departments', ['name' => "ZZ $tag Facilities", 'description' => 'Desks and parking']);
    $D = $r['data'] ?? [];
    $dId = (int)($D['id'] ?? 0);
    ok('an all-companies key whose analyst manages departments creates one (201)', $c === 201 && $dId > 0
        && ($D['description'] ?? '') === 'Desks and parking' && ($D['is_active'] ?? null) === true
        && ($D['default_sensitivity'] ?? '') === 'normal' && ($D['team_ids'] ?? null) === [], $j($c, $r));
    [$c, $r] = $call($full, 'POST', '/departments', ['name' => strtoupper("ZZ $tag Facilities")]);
    ok('a taken name, in any case, is 409 duplicate with the existing id', $c === 409 && ($r['error']['code'] ?? '') === 'duplicate'
        && (int)($r['error']['details']['existing_id'] ?? 0) === $dId, $j($c, $r));
    [$c, $r] = $call($full, 'POST', '/departments', ['description' => 'no name']);
    ok('no name is refused (422)', $c === 422 && ($r['error']['code'] ?? '') === 'missing_field', $j($c, $r));
    [$c, $r] = $call($keyB, 'POST', '/departments', ['name' => "ZZ $tag From B"]);
    ok('a key for one company cannot create a department (403)', $c === 403, $j($c, $r));
    if ($keyNo) {
        [$c, $r] = $call($keyNo, 'POST', '/departments', ['name' => "ZZ $tag From plain"]);
        ok('a key whose analyst may not manage departments cannot (403)', $c === 403, $j($c, $r));
    } else {
        echo "  SKIP  no analyst without the departments permission on this install\n";
    }
    ok('none of the refused ones was made', (int)$conn->query("SELECT COUNT(*) FROM departments WHERE name LIKE " . $conn->quote("ZZ $tag%"))->fetchColumn() === 1);

    [$c, $r] = $call($full, 'PATCH', "/departments/$dId", ['display_order' => 7]);
    ok('PATCH changes only what is sent', $c === 200 && ($r['data']['display_order'] ?? null) === 7
        && ($r['data']['description'] ?? '') === 'Desks and parking' && ($r['data']['name'] ?? '') === "ZZ $tag Facilities", $j($c, $r));
    [$c, $r] = $call($full, 'PATCH', "/departments/$dId", []);
    ok('PATCH with nothing to change is 422', $c === 422, $j($c, $r));
    [$c, $r] = $call($full, 'PATCH', '/departments/987654321', ['name' => 'x']);
    ok('an unknown department is 404', $c === 404, $j($c, $r));
    $stored = $conn->prepare('SELECT * FROM departments WHERE id = ?');
    $stored->execute([$dId]);
    $beforeRefusedPatch = $stored->fetch(PDO::FETCH_ASSOC);
    [$c, $r] = $call($full, 'PATCH', "/departments/$dId", ['description' => 'must not be saved', 'default_sensitivity' => 'secret']);
    ok('a sensitivity that is not normal or confidential is 422', $c === 422 && ($r['error']['code'] ?? '') === 'invalid_field', $j($c, $r));
    $stored->execute([$dId]);
    $afterRefusedPatch = $stored->fetch(PDO::FETCH_ASSOC);
    ok('a refused PATCH leaves the stored department unchanged', $afterRefusedPatch === $beforeRefusedPatch, json_encode($afterRefusedPatch));

    $refusedCreateName = "ZZ $tag Refused create";
    [$c, $r] = $call($full, 'POST', '/departments', ['name' => $refusedCreateName, 'description' => 'must not be saved', 'default_sensitivity' => 'secret']);
    ok('a refused create returns the same 422', $c === 422 && ($r['error']['code'] ?? '') === 'invalid_field', $j($c, $r));
    $refusedCreate = $conn->prepare('SELECT COUNT(*) FROM departments WHERE name = ?');
    $refusedCreate->execute([$refusedCreateName]);
    ok('a refused POST leaves no department behind', (int)$refusedCreate->fetchColumn() === 0);

    [$c, $r] = $call($full, 'GET', '/departments?name=' . rawurlencode(strtolower("ZZ $tag Facilities")));
    ok('GET /departments?name= finds it, ignoring case', $c === 200 && count($r['data'] ?? []) === 1 && (int)$r['data'][0]['id'] === $dId, $j($c, $r));
    [$c, $r] = $call($keyB, 'GET', "/departments/$dId");
    ok('(control) any key with reference.read may read a department', $c === 200 && (int)($r['data']['id'] ?? 0) === $dId, $j($c, $r));

    // ---------------------------------------------------------------- teams
    echo "Teams\n";
    [$c, $r] = $call($full, 'POST', '/teams', ['name' => "ZZ $tag Field", 'description' => 'On site']);
    $t1 = (int)($r['data']['id'] ?? 0);
    ok('an administrator key for all companies creates a team (201)', $c === 201 && $t1 > 0 && ($r['data']['department_ids'] ?? null) === [], $j($c, $r));
    [$c, $r] = $call($full, 'POST', '/teams', ['name' => "ZZ $tag Second", 'is_active' => false]);
    $t2 = (int)($r['data']['id'] ?? 0);
    ok('(control) a second, inactive team', $c === 201 && ($r['data']['is_active'] ?? null) === false, $j($c, $r));
    [$c, $r] = $call($full, 'POST', '/teams', ['name' => strtolower("ZZ $tag Field")]);
    ok('a taken team name is 409 duplicate with the existing id', $c === 409 && (int)($r['error']['details']['existing_id'] ?? 0) === $t1, $j($c, $r));
    [$c, $r] = $call($keyB, 'POST', '/teams', ['name' => "ZZ $tag From B"]);
    ok('a key for one company cannot create a team (403)', $c === 403, $j($c, $r));
    if ($keyNo) {
        [$c, $r] = $call($keyNo, 'PATCH', "/teams/$t1", ['description' => 'x']);
        ok('a key that is not an administrator cannot change a team (403)', $c === 403, $j($c, $r));
    }
    [$c, $r] = $call($full, 'PATCH', "/teams/$t1", ['description' => 'On site, UK']);
    ok('PATCH a team changes only what is sent', $c === 200 && ($r['data']['description'] ?? '') === 'On site, UK' && ($r['data']['name'] ?? '') === "ZZ $tag Field", $j($c, $r));
    [$c, $r] = $call($full, 'GET', '/teams?name=' . rawurlencode("ZZ $tag Field"));
    ok('GET /teams?name= finds it', $c === 200 && count($r['data'] ?? []) === 1 && (int)$r['data'][0]['id'] === $t1, $j($c, $r));
    [$c, $r] = $call($full, 'GET', '/teams?active=false');
    $inactive = array_map(function ($t) { return (int)$t['id']; }, $r['data'] ?? []);
    ok('?active=false lists the inactive one and not the active one', in_array($t2, $inactive, true) && !in_array($t1, $inactive, true), $j($c, $r));

    echo "A department's teams\n";
    [$c, $r] = $call($full, 'PUT', "/departments/$dId/teams", ['team_ids' => [$t1, $t2]]);
    ok('PUT .../teams sets the list', $c === 200 && count($r['data']['team_ids'] ?? []) === 2, $j($c, $r));
    [$c, $r] = $call($full, 'GET', "/teams/$t1");
    ok('...and the team shows the department', $c === 200 && in_array($dId, $r['data']['department_ids'] ?? [], true), $j($c, $r));
    [$c, $r] = $call($full, 'PUT', "/departments/$dId/teams", ['team_ids' => [$t1, 987654321]]);
    ok('an unknown team is 422 and names it', $c === 422 && in_array(987654321, $r['error']['details']['missing_team_ids'] ?? [], true), $j($c, $r));
    [$c, $r] = $call($full, 'GET', "/departments/$dId");
    ok('...and the list is unchanged', count($r['data']['team_ids'] ?? []) === 2, $j($c, $r));
    [$c, $r] = $call($full, 'PUT', "/departments/$dId/teams", ['team_ids' => [$t2]]);
    ok('PUT replaces the whole list', $c === 200 && ($r['data']['team_ids'] ?? null) === [$t2], $j($c, $r));
    [$c, $r] = $call($full, 'PUT', "/departments/$dId/teams", []);
    ok('no team_ids is 422', $c === 422, $j($c, $r));

    // ---------------------------------------------------------------- locations
    echo "Locations\n";
    [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag UK"]);
    $uk = (int)($r['data']['id'] ?? 0);
    ok('a top-level location goes in the key\'s default company', $c === 201 && $uk > 0 && (int)($r['data']['company_id'] ?? 0) === $defaultId
        // TRAP: never `($x ?? 'y') === null` - ?? turns the null into 'y'; array_key_exists does it.
        && array_key_exists('parent_id', $r['data'] ?? []) && $r['data']['parent_id'] === null
        && ($r['data']['is_shared'] ?? null) === false, $j($c, $r));
    [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag London", 'parent_id' => $uk]);
    $london = (int)($r['data']['id'] ?? 0);
    ok('a child takes its parent, and its path shows both', $c === 201 && (int)($r['data']['parent_id'] ?? 0) === $uk
        && str_contains((string)($r['data']['path'] ?? ''), "ZZ $tag UK"), $j($c, $r));
    [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag Floor 2", 'parent_id' => $london]);
    $floor = (int)($r['data']['id'] ?? 0);
    ok('(control) a third level', $c === 201 && $floor > 0, $j($c, $r));

    [$c, $r] = $call($full, 'PATCH', "/asset-locations/$uk", ['parent_id' => $floor]);
    ok('moving a location inside its own subtree is 422', $c === 422, $j($c, $r));
    [$c, $r] = $call($full, 'PATCH', "/asset-locations/$floor", ['parent_id' => $uk, 'display_order' => 3]);
    ok('(control) a real move works', $c === 200 && (int)($r['data']['parent_id'] ?? 0) === $uk && ($r['data']['display_order'] ?? null) === 3, $j($c, $r));
    [$c, $r] = $call($full, 'PATCH', "/asset-locations/$floor", ['company_id' => $companyB]);
    ok('company_id on PATCH is 422 (a location stays in its company)', $c === 422, $j($c, $r));

    [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag B office", 'company_id' => $companyB]);
    $bOffice = (int)($r['data']['id'] ?? 0);
    ok('an all-companies key makes one in company_id', $c === 201 && (int)($r['data']['company_id'] ?? 0) === $companyB, $j($c, $r));
    [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag cross", 'parent_id' => $bOffice]);
    ok('another company\'s location cannot be the parent (422)', $c === 422, $j($c, $r));

    [$c, $r] = $call($keyB, 'POST', '/asset-locations', ['name' => "ZZ $tag B floor", 'parent_id' => $bOffice]);
    $bFloor = (int)($r['data']['id'] ?? 0);
    ok('a key for company B creates in B without saying so', $c === 201 && (int)($r['data']['company_id'] ?? 0) === $companyB, $j($c, $r));
    [$c, $r] = $call($keyB, 'POST', '/asset-locations', ['name' => "ZZ $tag sneak", 'company_id' => $defaultId]);
    ok('...but not in a company outside the key (403)', $c === 403, $j($c, $r));
    [$c, $r] = $call($keyB, 'GET', "/asset-locations/$uk");
    ok('another company\'s location is 404 for it', $c === 404, $j($c, $r));
    [$c, $r] = $call($keyB, 'PATCH', "/asset-locations/$uk", ['name' => 'taken over']);
    ok('...and cannot be changed (404, the same as unknown)', $c === 404, $j($c, $r));
    ok('...and was not', $conn->query("SELECT name FROM asset_locations WHERE id = $uk")->fetchColumn() === "ZZ $tag UK");
    [$c, $r] = $call($keyB, 'GET', "/asset-locations/$bFloor");
    ok('(control) it reads its own', $c === 200 && (int)($r['data']['id'] ?? 0) === $bFloor, $j($c, $r));

    if ($keyNo) {
        [$c, $r] = $call($keyNo, 'POST', '/asset-locations', ['name' => "ZZ $tag plain"]);
        ok('an analyst who may not change locations cannot (403)', $c === 403, $j($c, $r));
    }

    echo "Shared locations\n";
    if ($sharedReady) {
        [$c, $r] = $call($keyB, 'POST', '/asset-locations', ['name' => "ZZ $tag DC by B", 'is_shared' => true]);
        ok('a key for one company cannot make a shared location (403)', $c === 403, $j($c, $r));
        [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag Data centre", 'is_shared' => true]);
        $dc = (int)($r['data']['id'] ?? 0);
        ok('an all-companies key makes one: shared, no company', $c === 201 && ($r['data']['is_shared'] ?? null) === true
            && array_key_exists('company_id', $r['data'] ?? []) && $r['data']['company_id'] === null, $j($c, $r));
        [$c, $r] = $call($keyB, 'GET', "/asset-locations/$dc");
        ok('company B sees it', $c === 200, $j($c, $r));
        [$c, $r] = $call($keyB, 'POST', '/asset-locations', ['name' => "ZZ $tag B rack", 'parent_id' => $dc]);
        $bRack = (int)($r['data']['id'] ?? 0);
        ok('...and may put its own location inside it', $c === 201 && (int)($r['data']['company_id'] ?? 0) === $companyB, $j($c, $r));
        [$c, $r] = $call($keyB, 'PATCH', "/asset-locations/$dc", ['name' => 'renamed by B']);
        ok('...but not change the shared one (403)', $c === 403, $j($c, $r));
        [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag Hall A", 'parent_id' => $dc, 'is_shared' => true]);
        $hall = (int)($r['data']['id'] ?? 0);
        ok('(control) a shared location inside a shared one', $c === 201 && $hall > 0, $j($c, $r));
        [$c, $r] = $call($full, 'POST', '/asset-locations', ['name' => "ZZ $tag shared under private", 'parent_id' => $uk, 'is_shared' => true]);
        ok('a shared location inside a private one is 422', $c === 422, $j($c, $r));
        [$c, $r] = $call($full, 'PATCH', "/asset-locations/$dc", ['is_shared' => false]);
        ok('unsharing while a shared location sits inside it is 409', $c === 409, $j($c, $r));
        [$c, $r] = $call($full, 'PATCH', "/asset-locations/$dc", ['display_order' => 2]);
        ok('(control) the all-companies key changes it, and it stays shared', $c === 200 && ($r['data']['is_shared'] ?? null) === true, $j($c, $r));
    } else {
        echo "  SKIP  shared locations: run Database Verification first\n";
    }

    echo "Finding them again\n";
    [$c, $r] = $call($full, 'GET', '/asset-locations?name=' . rawurlencode(strtolower("ZZ $tag London")));
    ok('GET /asset-locations?name= finds one, ignoring case', $c === 200 && count($r['data'] ?? []) === 1 && (int)$r['data'][0]['id'] === $london, $j($c, $r));
    [$c, $r] = $call($full, 'GET', "/asset-locations?parent_id=$uk");
    $kids = array_map(function ($l) { return (int)$l['id']; }, $r['data'] ?? []);
    ok('?parent_id= lists the ones directly inside', $c === 200 && in_array($london, $kids, true) && in_array($floor, $kids, true) && !in_array($uk, $kids, true), $j($c, $r));
    [$c, $r] = $call($full, 'GET', '/asset-locations?parent_id=abc');
    ok('a parent_id that is not a number is 400', $c === 400, $j($c, $r));

    // ---------------------------------------------------------------- the screens
    // The screens' endpoints now call the same services: their answers must not change.
    echo "The screens (same services)\n";
    $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ini_get('session.save_path')), '/\\');
    $sid = 'zzorg' . bin2hex(random_bytes(6));
    $csrf = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
    $screen = function (string $path, array $post) use ($base, $sid, $csrf): array {
        $ch = curl_init("$base/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => "PHPSESSID=$sid",
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $csrf"]]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };
    try {
        $r = $screen('api/tickets/save_department.php', ['id' => null, 'name' => "ZZ $tag Screen dept", 'description' => 'd', 'display_order' => 1, 'is_active' => 1]);
        $sd = (int)$conn->query("SELECT id FROM departments WHERE name = " . $conn->quote("ZZ $tag Screen dept"))->fetchColumn();
        ok('Departments screen: a new department saves ({success, raised})', !empty($r['success']) && array_key_exists('raised', $r) && $sd > 0, json_encode($r));
        $r = $screen('api/tickets/save_department.php', ['id' => null, 'name' => "ZZ $tag Screen dept", 'description' => '', 'display_order' => 0, 'is_active' => 1]);
        ok('...the same name again is a plain sentence, not a database error', empty($r['success']) && ($r['error'] ?? '') === 'A department with that name already exists.', json_encode($r));
        $r = $screen('api/tickets/save_department.php', ['id' => $sd, 'name' => "ZZ $tag Screen dept", 'description' => 'changed', 'display_order' => 1, 'is_active' => 0]);
        ok('...an edit saves, switching it off', !empty($r['success']) && (int)$conn->query("SELECT is_active FROM departments WHERE id = $sd")->fetchColumn() === 0, json_encode($r));
        $r = $screen('api/tickets/save_department_teams.php', ['department_id' => $sd, 'team_ids' => [$t1]]);
        ok('...its teams save', !empty($r['success']) && (int)$conn->query("SELECT COUNT(*) FROM department_teams WHERE department_id = $sd AND team_id = $t1")->fetchColumn() === 1, json_encode($r));
        $r = $screen('api/tickets/save_department_teams.php', ['department_id' => $sd, 'team_ids' => [987654321]]);
        ok('...an unknown team is refused and the list kept', empty($r['success'])
            && (int)$conn->query("SELECT COUNT(*) FROM department_teams WHERE department_id = $sd")->fetchColumn() === 1, json_encode($r));

        $r = $screen('api/tickets/save_team.php', ['id' => null, 'name' => "ZZ $tag Screen team", 'description' => '', 'display_order' => 0, 'is_active' => 1, 'can_access_all_modules' => 0, 'auth_method' => '']);
        $st = (int)($r['id'] ?? 0);
        ok('Teams screen: a new team saves with its message and sign-in outcome', !empty($r['success']) && ($r['message'] ?? '') === 'Team created successfully'
            && $st > 0 && isset($r['signin']['changed']), json_encode($r));
        $r = $screen('api/tickets/save_team.php', ['id' => $st, 'name' => "ZZ $tag Screen team", 'description' => 'now described', 'display_order' => 2, 'is_active' => 1, 'can_access_all_modules' => 0, 'auth_method' => '']);
        ok('...an edit saves', !empty($r['success']) && ($r['message'] ?? '') === 'Team updated successfully'
            && $conn->query("SELECT description FROM teams WHERE id = $st")->fetchColumn() === 'now described', json_encode($r));
        $r = $screen('api/tickets/save_team.php', ['id' => $st, 'name' => "ZZ $tag Field", 'description' => '', 'display_order' => 0, 'is_active' => 1]);
        ok('...renaming it to another team\'s name is refused', empty($r['success']) && ($r['error'] ?? '') === 'A team with that name already exists.', json_encode($r));

        $r = $screen('api/assets/save_asset_location.php', ['name' => "ZZ $tag Screen site", 'parent_id' => '', 'display_order' => 0]);
        ok('Locations screen: a new location saves', !empty($r['success']) && (int)($r['id'] ?? 0) > 0, json_encode($r));
        $r = $screen('api/assets/save_asset_location.php', ['id' => $uk, 'name' => "ZZ $tag UK", 'parent_id' => $floor, 'display_order' => 0]);
        ok('...a move into its own subtree gives the screen\'s sentence', empty($r['success']) && ($r['error'] ?? '') === 'That move would nest a location inside itself', json_encode($r));
    } finally {
        @unlink("$sessDir/sess_$sid");
    }
} finally {
    // Children before parents: newest first.
    $conn->exec("DELETE FROM asset_locations WHERE name LIKE " . $conn->quote("ZZ $tag%") . " ORDER BY id DESC");
    $conn->exec("DELETE dt FROM department_teams dt JOIN departments d ON d.id = dt.department_id WHERE d.name LIKE " . $conn->quote("ZZ $tag%"));
    $conn->exec("DELETE FROM departments WHERE name LIKE " . $conn->quote("ZZ $tag%"));
    $conn->exec("DELETE FROM teams WHERE name LIKE " . $conn->quote("ZZ $tag%"));
    if ($keyIds) $conn->exec("DELETE FROM api_keys WHERE id IN (" . implode(',', $keyIds) . ")");
    if ($companyB) $conn->exec("DELETE FROM tenants WHERE id = $companyB");
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM asset_locations WHERE name LIKE " . $conn->quote("ZZ $tag%") . ")
        + (SELECT COUNT(*) FROM departments WHERE name LIKE " . $conn->quote("ZZ $tag%") . ")
        + (SELECT COUNT(*) FROM teams WHERE name LIKE " . $conn->quote("ZZ $tag%") . ")")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
