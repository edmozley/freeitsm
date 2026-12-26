<?php
/**
 * FreeITSM REST API v1 - organisational data: departments, teams and locations.
 *
 * Enterprise readiness: a migration from another service desk brings its departments,
 * teams and sites with it, and until now those could only be typed into the screens.
 *
 *   GET   /departments/{id}            one department, with its teams
 *   POST  /departments                 create
 *   PATCH /departments/{id}            change only the fields sent
 *   PUT   /departments/{id}/teams      set the teams that work it (the whole list)
 *   GET   /teams                       every team (?name= ?active=)
 *   GET   /teams/{id}                  one team, with its departments
 *   POST  /teams                       create
 *   PATCH /teams/{id}                  change only the fields sent
 *   GET   /asset-locations/{id}        one location the key's companies can see
 *   POST  /asset-locations             create, in company_id (else the key's default company)
 *   PATCH /asset-locations/{id}        change only the fields sent
 * (GET /departments and GET /asset-locations, the lists, are in reference.php and assets.php.)
 *
 * Every rule is in a service shared with the screens: DepartmentsService, TeamsService,
 * AssetLocationsService. This adapter adds the KEY rules:
 *
 * 🔴 COMPANIES. Departments and teams belong to the whole install (no tenant_id), so
 * changing one needs a key scoped to ALL companies - a key for one client must not
 * rename the department every other client files tickets in (the companies.php rule).
 * Locations are one company's own: a key works only in the companies it is scoped to,
 * an unknown id and one in another company give the same 404, and a SHARED location
 * (every company's) needs a key for all companies, as the screen needs an analyst who
 * can reach them all.
 *
 * 🔴 THE ANALYST. A key acts as an analyst, and may do only what that analyst may do on
 * the screen: departments need tickets.departments (Tickets -> Settings), teams an
 * administrator (System -> Teams), locations an administrator or Assets with
 * assets.locations (#311).
 *
 * 🔴 NOT HERE: what a team grants - modules, companies, sign-in method, members. They
 * hand out access; they stay on System -> Teams and PATCH /analysts/{id}/access.
 */

require_once dirname(__DIR__, 3) . '/includes/rbac.php';   // analystHasCapability()
require_once dirname(__DIR__, 3) . '/includes/services/departments.php';
require_once dirname(__DIR__, 3) . '/includes/services/teams.php';
require_once dirname(__DIR__, 3) . '/includes/services/asset_locations.php';

/** 403 unless the key may change install-wide records: scoped to all companies, acting as someone. */
function apiOrgRequireAllCompanies(array $apiKey, string $what): int
{
    if ($apiKey['company_scope'] !== null) {
        apiError(403, 'forbidden', "Changing $what needs a key scoped to all companies: they belong to the whole install, not one company.");
    }
    if (empty($apiKey['analyst_id'])) {
        apiError(403, 'forbidden', "Changing $what needs a key that acts as an analyst.");
    }
    return (int)$apiKey['analyst_id'];
}

/** The writable fields of a request body, type-checked. Unknown keys are ignored. */
function apiOrgInput(array $body, array $text, array $ints, array $bools, array $nullableInts = []): array
{
    $in = [];
    foreach ($text as $k) {
        if (!array_key_exists($k, $body)) continue;
        if ($body[$k] !== null && !is_string($body[$k])) apiError(422, 'invalid_field', "'$k' must be text.");
        $in[$k] = $body[$k];
    }
    foreach ($ints as $k) {
        if (!array_key_exists($k, $body)) continue;
        if (!is_int($body[$k]) && !(is_string($body[$k]) && preg_match('/^-?\d+$/', $body[$k]))) {
            apiError(422, 'invalid_field', "'$k' must be a whole number.");
        }
        $in[$k] = (int)$body[$k];
    }
    foreach ($nullableInts as $k) {
        if (!array_key_exists($k, $body)) continue;
        if ($body[$k] !== null && !is_int($body[$k]) && !(is_string($body[$k]) && ctype_digit($body[$k]))) {
            apiError(422, 'invalid_field', "'$k' must be an id or null.");
        }
        $in[$k] = $body[$k] === null ? null : (int)$body[$k];
    }
    foreach ($bools as $k) {
        if (!array_key_exists($k, $body)) continue;
        if (!is_bool($body[$k]) && !in_array($body[$k], [0, 1, '0', '1'], true)) {
            apiError(422, 'invalid_field', "'$k' must be true or false.");
        }
        $in[$k] = (bool)(int)$body[$k];
    }
    return $in;
}

/** ?active= -> true / false / null (both). */
function apiOrgActiveFilter(): ?bool
{
    if (!isset($_GET['active']) || trim((string)$_GET['active']) === '') return null;
    $v = strtolower(trim((string)$_GET['active']));
    if (in_array($v, ['true', '1', 'yes'], true)) return true;
    if (in_array($v, ['false', '0', 'no'], true)) return false;
    if ($v !== 'all') apiError(400, 'invalid_parameter', "'active' must be true, false or all.");
    return null;
}

// ---------------------------------------------------------------------------
// Departments
// ---------------------------------------------------------------------------

function apiDepartmentShape(PDO $conn, array $d): array
{
    return [
        'id'                  => (int)$d['id'],
        'name'                => $d['name'],
        'description'         => $d['description'],
        'display_order'       => (int)$d['display_order'],
        'is_active'           => (bool)$d['is_active'],
        'default_sensitivity' => ($d['default_sensitivity'] ?? 'normal') === 'confidential' ? 'confidential' : 'normal',
        'default_team_id'     => isset($d['default_team_id']) ? (int)$d['default_team_id'] : null,
        'team_ids'            => DepartmentsService::teamIds($conn, (int)$d['id']),
    ];
}

/** 403 unless this key's analyst manages departments (Tickets -> Settings -> Departments). */
function apiDepartmentsRequireManager(PDO $conn, array $apiKey): void
{
    $analystId = apiOrgRequireAllCompanies($apiKey, 'departments');
    if (!analystHasCapability($conn, $analystId, Cap::TICKETS_DEPARTMENTS)) {
        apiError(403, 'forbidden', 'Changing departments needs a key whose analyst may manage them (the tickets.departments permission), as Tickets -> Settings -> Departments does.');
    }
}

// GET /departments/{id}
function apiDepartmentsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    $d = DepartmentsService::get($conn, (int)$params[0]);
    if (!$d) apiError(404, 'not_found', 'Department not found.');
    apiRespond(apiDepartmentShape($conn, $d));
}

// POST /departments
function apiDepartmentsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiDepartmentsRequireManager($conn, $apiKey);
    $in = apiOrgInput($body, ['name', 'description', 'default_sensitivity'], ['display_order'], ['is_active'], ['default_team_id']);
    try {
        $r = DepartmentsService::save($conn, $in, null);
        apiRespond(apiDepartmentShape($conn, DepartmentsService::get($conn, $r['id'])) + ['tickets_made_confidential' => $r['raised']], 201);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// PATCH /departments/{id}
function apiDepartmentsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    if (!DepartmentsService::get($conn, $id)) apiError(404, 'not_found', 'Department not found.');
    apiDepartmentsRequireManager($conn, $apiKey);
    $in = apiOrgInput($body, ['name', 'description', 'default_sensitivity'], ['display_order'], ['is_active'], ['default_team_id']);
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    try {
        $r = DepartmentsService::save($conn, $in, $id);
        apiRespond(apiDepartmentShape($conn, DepartmentsService::get($conn, $id)) + ['tickets_made_confidential' => $r['raised']]);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// PUT /departments/{id}/teams - {"team_ids": [..]}; the whole list, [] for none.
function apiDepartmentsSetTeams(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    if (!DepartmentsService::get($conn, $id)) apiError(404, 'not_found', 'Department not found.');
    apiDepartmentsRequireManager($conn, $apiKey);
    if (!array_key_exists('team_ids', $body) || !is_array($body['team_ids'])) {
        apiError(422, 'missing_field', "'team_ids' must be a list of team ids ([] for none).");
    }
    foreach ($body['team_ids'] as $t) {
        if (!is_int($t) && !(is_string($t) && ctype_digit($t))) apiError(422, 'invalid_field', "'team_ids' must hold whole numbers.");
    }
    try {
        DepartmentsService::setTeams($conn, $id, $body['team_ids']);
        apiRespond(apiDepartmentShape($conn, DepartmentsService::get($conn, $id)));
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// ---------------------------------------------------------------------------
// Teams
// ---------------------------------------------------------------------------

function apiTeamShape(PDO $conn, array $t): array
{
    return [
        'id'             => (int)$t['id'],
        'name'           => $t['name'],
        'description'    => $t['description'],
        'display_order'  => (int)$t['display_order'],
        'is_active'      => (bool)$t['is_active'],
        'department_ids' => TeamsService::departmentIds($conn, (int)$t['id']),
    ];
}

/** 403 unless this key's analyst is an administrator (System -> Teams is admin-only, issue #34). */
function apiTeamsRequireManager(PDO $conn, array $apiKey): void
{
    $analystId = apiOrgRequireAllCompanies($apiKey, 'teams');
    if (!analystIsAdmin($conn, $analystId)) {
        apiError(403, 'forbidden', 'Changing teams needs a key that acts as a System administrator, as System -> Teams does in the app.');
    }
}

// GET /teams - ?name= finds one by name (ignoring case); ?active= true / false / all (default all).
function apiTeamsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $where = [];
    $args = [];
    if (isset($_GET['name']) && trim((string)$_GET['name']) !== '') {
        $where[] = 'LOWER(name) = LOWER(?)';
        $args[] = trim((string)$_GET['name']);
    }
    $active = apiOrgActiveFilter();
    if ($active !== null) {
        $where[] = 'is_active = ?';
        $args[] = $active ? 1 : 0;
    }
    $st = $conn->prepare("SELECT id, name, description, display_order, is_active FROM teams"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY display_order, name");
    $st->execute($args);
    apiRespond(array_map(function ($t) use ($conn) { return apiTeamShape($conn, $t); }, $st->fetchAll(PDO::FETCH_ASSOC)));
}

// GET /teams/{id}
function apiTeamsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    $t = TeamsService::get($conn, (int)$params[0]);
    if (!$t) apiError(404, 'not_found', 'Team not found.');
    apiRespond(apiTeamShape($conn, $t));
}

// POST /teams
function apiTeamsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiTeamsRequireManager($conn, $apiKey);
    $in = apiOrgInput($body, ['name', 'description'], ['display_order'], ['is_active']);
    try {
        $id = TeamsService::save($conn, $in, null);
        TeamsService::applySignIn($conn, $id);
        apiRespond(apiTeamShape($conn, TeamsService::get($conn, $id)), 201);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// PATCH /teams/{id}
function apiTeamsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    if (!TeamsService::get($conn, $id)) apiError(404, 'not_found', 'Team not found.');
    apiTeamsRequireManager($conn, $apiKey);
    $in = apiOrgInput($body, ['name', 'description'], ['display_order'], ['is_active']);
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    try {
        TeamsService::save($conn, $in, $id);
        // Switching a team off can move the sign-in method of its "Follow team" members (GH #41).
        TeamsService::applySignIn($conn, $id);
        apiRespond(apiTeamShape($conn, TeamsService::get($conn, $id)));
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// ---------------------------------------------------------------------------
// Locations
// ---------------------------------------------------------------------------

/** The location row, or null when unknown OR outside the key's companies (the same 404). */
function apiLocationVisible(PDO $conn, array $apiKey, int $id): ?array
{
    $shared = assetLocationsSharedReady($conn);
    $st = $conn->prepare("SELECT id, name, parent_id, display_order, tenant_id" . ($shared ? ", is_shared" : ", 0 AS is_shared")
        . " FROM asset_locations WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if ((int)$row['is_shared'] === 1) return $row;   // every company's
    $owner = $row['tenant_id'] === null ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
    return apiKeyCanAccessTenant($conn, $apiKey, $owner) ? $row : null;
}

function apiLocationShape(PDO $conn, array $r, array $apiKey): array
{
    $isShared = (int)$r['is_shared'] === 1;
    return [
        'id'            => (int)$r['id'],
        'name'          => $r['name'],
        'parent_id'     => $r['parent_id'] !== null ? (int)$r['parent_id'] : null,
        'display_order' => (int)$r['display_order'],
        'is_shared'     => $isShared,
        // null for a shared one (it is every company's); the Default company owns the NULL rows.
        'company_id'    => $isShared ? null : ($r['tenant_id'] === null ? getDefaultTenantId($conn) : (int)$r['tenant_id']),
        // The path as the key's companies see it: an ancestor they may not see is not named.
        'path'          => apiAssetLocationPath($conn, (int)$r['id'], readerCompanyScope($conn, (int)($apiKey['analyst_id'] ?? 0), $apiKey['company_scope'] ?? null)),
    ];
}

/** 403 unless this key's analyst may change locations: an administrator, or Assets + assets.locations (#311). */
function apiLocationsRequireManager(PDO $conn, array $apiKey): int
{
    $analystId = (int)($apiKey['analyst_id'] ?? 0);
    if ($analystId <= 0) apiError(403, 'forbidden', 'Changing locations needs a key that acts as an analyst.');
    if (analystIsAdmin($conn, $analystId)) return $analystId;
    if (!analystCanAccessModule($conn, $analystId, 'assets') || !analystHasCapability($conn, $analystId, Cap::ASSETS_LOCATIONS)) {
        apiError(403, 'forbidden', 'Changing locations needs a key whose analyst is an administrator, or has Assets and the assets.locations permission, as on the Locations screens.');
    }
    return $analystId;
}

/** May this key work on SHARED locations? A key for all companies, acting as someone who can reach them all. */
function apiLocationsCanShare(PDO $conn, array $apiKey, int $analystId): bool
{
    return $apiKey['company_scope'] === null && analystHasAllTenantAccess($conn, $analystId);
}

// GET /asset-locations/{id}
function apiAssetLocationsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    $row = apiLocationVisible($conn, $apiKey, (int)$params[0]);
    if (!$row) apiError(404, 'not_found', 'Location not found.');
    apiRespond(apiLocationShape($conn, $row, $apiKey));
}

// POST /asset-locations - in company_id, else the key's default company; is_shared for everyone's.
function apiAssetLocationsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    $analystId = apiLocationsRequireManager($conn, $apiKey);
    $in = apiOrgInput($body, ['name'], ['display_order'], ['is_shared'], ['parent_id', 'company_id']);
    $company = array_key_exists('company_id', $in) && $in['company_id'] !== null
        ? (int)$in['company_id'] : apiKeyDefaultTenantId($conn, $apiKey);
    unset($in['company_id']);
    if (!apiKeyCanAccessTenant($conn, $apiKey, $company)) {
        apiError(403, 'forbidden', 'This API key is not scoped to that company.');
    }
    try {
        $id = AssetLocationsService::save($conn, $in, null, $company, apiLocationsCanShare($conn, $apiKey, $analystId));
        apiRespond(apiLocationShape($conn, apiLocationVisible($conn, $apiKey, $id), $apiKey), 201);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// PATCH /asset-locations/{id} - a location stays in its company (sharing or unsharing aside).
function apiAssetLocationsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    $row = apiLocationVisible($conn, $apiKey, $id);
    if (!$row) apiError(404, 'not_found', 'Location not found.');
    $analystId = apiLocationsRequireManager($conn, $apiKey);
    if (array_key_exists('company_id', $body)) {
        apiError(422, 'invalid_field', "A location cannot be moved to another company; 'company_id' is only for POST.");
    }
    $in = apiOrgInput($body, ['name'], ['display_order'], ['is_shared'], ['parent_id']);
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    // Act as the company that owns it (a shared one: the Default company, whose view
    // includes every shared location - the service then asks for the all-companies right).
    $company = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
    try {
        AssetLocationsService::save($conn, $in, $id, $company, apiLocationsCanShare($conn, $apiKey, $analystId));
        apiRespond(apiLocationShape($conn, apiLocationVisible($conn, $apiKey, $id), $apiKey));
    } catch (ServiceError $e) { apiFailFromService($e); }
}
