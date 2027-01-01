<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Network Mapper portal audience choices and save authorization.
 *
 * Regression for portal options offering every company and People group to a
 * restricted analyst, and saveView() checking only that audience ids exist.
 * Fixtures are real tenant grants, directory providers/groups/members and an
 * analyst with Full Network Mapper access. Expected results come from those
 * fixtures, not from the implementation's scope helper.
 *
 * Run against a throwaway database:
 *   FREEITSM_TEST_DATABASE=<db> php tests/network-mapper-portal-scope.php [base-url]
 *
 * The service methods commit internally, so fixtures are tracked and removed in
 * finally rather than hidden in an outer transaction. With a base URL, core
 * cases also run through the real analyst GET/POST endpoint and CSRF-checked
 * session adapter. All names use a unique ZZ prefix; cleanup must report zero.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/network_portal.php';

$BASE = isset($argv[1]) ? rtrim($argv[1], '/') . '/' : null;
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
$code = function (callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
};

$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at; this test writes real scope fixtures.\n");
}
if (!NetworkPortalService::ready($conn)) { echo "Run Database Verification first (the portal tables are missing).\n"; exit(1); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin) { echo "Needs an active administrator for the all-company control.\n"; exit(1); }
try { $conn->query("SELECT 1 FROM directory_groups LIMIT 0"); }
catch (PDOException $e) { echo "Run Database Verification first: no directory_groups table\n"; exit(1); }

$ctxAdmin = new ActorContext($admin, null, 'ui', 'en', 'ZZ scope admin');
$prefix = 'ZZ-NMPS-' . bin2hex(random_bytes(5));
$ids = ['tenants' => [], 'analysts' => [], 'teams' => [], 'providers' => [], 'groups' => [], 'users' => [], 'diagrams' => []];
$sessionFiles = [];
$settingBefore = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'self_service_maps'")->fetchColumn();
$cleanupErrors = [];

$deleteIn = function (string $table, string $column, array $values) use ($conn): void {
    $values = array_values(array_unique(array_map('intval', $values)));
    if (!$values) return;
    $ph = implode(',', array_fill(0, count($values), '?'));
    $conn->prepare("DELETE FROM `$table` WHERE `$column` IN ($ph)")->execute($values);
};

echo "\nNetwork Mapper portal audience scope\n" . str_repeat('=', 70) . "\n";
try {
    $tenant = function (string $label) use ($conn, $prefix, &$ids): int {
        $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute([$prefix . ' ' . $label]);
        $id = (int)$conn->lastInsertId(); $ids['tenants'][] = $id; return $id;
    };
    $mine = $tenant('mine');
    $theirs = $tenant('theirs');

    // Required analyst columns are explicit; the placeholder hash is never used
    // for login and is never printed. HTTP tests use direct disposable sessions.
    $conn->prepare("INSERT INTO analysts
        (username, password_hash, full_name, email, is_active, totp_enabled, trust_device_enabled,
         failed_login_count, auth_follow_team, can_access_all_tenants, is_admin, can_access_all_modules,
         help_assistant, help_assistant_named, talk_access, extension_access, must_change_password,
         mfa_failed_count, is_demo)
        VALUES (?, ?, ?, ?, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)")
        ->execute([$prefix . '-analyst', 'zz-not-used', $prefix . ' Restricted', $prefix . '-analyst@example.invalid']);
    $restricted = (int)$conn->lastInsertId(); $ids['analysts'][] = $restricted;
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$restricted, $mine]);
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, 'network-mapper', 'full')")->execute([$restricted]);

    // A second analyst has no own company flag or direct tenant grants. Their
    // all-company reach comes only from this active all-access team.
    $conn->prepare("INSERT INTO analysts
        (username, password_hash, full_name, email, is_active, totp_enabled, trust_device_enabled,
         failed_login_count, auth_follow_team, can_access_all_tenants, is_admin, can_access_all_modules,
         help_assistant, help_assistant_named, talk_access, extension_access, must_change_password,
         mfa_failed_count, is_demo)
        VALUES (?, ?, ?, ?, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)")
        ->execute([$prefix . '-team-analyst', 'zz-not-used', $prefix . ' Team all-access', $prefix . '-team-analyst@example.invalid']);
    $teamAnalyst = (int)$conn->lastInsertId(); $ids['analysts'][] = $teamAnalyst;
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, 'network-mapper', 'full')")->execute([$teamAnalyst]);
    $conn->prepare("INSERT INTO teams (name, can_access_all_tenants, can_access_all_modules, is_active) VALUES (?, 1, 0, 1)")
        ->execute([$prefix . ' all-access team']);
    $teamId = (int)$conn->lastInsertId(); $ids['teams'][] = $teamId;
    $conn->prepare("INSERT INTO analyst_teams (analyst_id, team_id) VALUES (?, ?)")->execute([$teamAnalyst, $teamId]);

    $provider = function (?int $tenantId, string $label) use ($conn, $prefix, &$ids): int {
        $conn->prepare("INSERT INTO auth_providers (protocol, display_name, issuer_url, client_id, tenant_id, enabled)
                        VALUES ('oidc', ?, ?, ?, ?, 1)")
            ->execute([$prefix . ' ' . $label, 'https://login.microsoftonline.com/' . $prefix . '/v2.0', $prefix . '-' . $label, $tenantId]);
        $id = (int)$conn->lastInsertId(); $ids['providers'][] = $id; return $id;
    };
    $group = function (int $providerId, string $label, int $active = 1) use ($conn, $prefix, &$ids): int {
        $conn->prepare("INSERT INTO directory_groups (provider_id, external_id, display_name, is_active, member_count)
                        VALUES (?, ?, ?, ?, 0)")
            ->execute([$providerId, $prefix . '-' . $label, $prefix . ' ' . $label, $active]);
        $id = (int)$conn->lastInsertId(); $ids['groups'][] = $id; return $id;
    };
    $person = function (int $tenantId, string $label) use ($conn, $prefix, &$ids): int {
        $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")
            ->execute([$prefix . '-' . $label . '@example.invalid', $prefix . ' ' . $label, $tenantId]);
        $id = (int)$conn->lastInsertId(); $ids['users'][] = $id; return $id;
    };
    $pGlobal = $provider(null, 'global-provider');
    $pTheirs = $provider($theirs, 'client-provider');
    $gGlobal = $group($pGlobal, 'global-active');
    $gTheirs = $group($pTheirs, 'client-active');
    $gInactive = $group($pGlobal, 'global-inactive', 0);
    $uMine = $person($mine, 'mine');
    $uTheirs = $person($theirs, 'theirs');
    $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$gGlobal, $uMine]);
    $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$gTheirs, $uTheirs]);
    $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$gInactive, $uMine]);

    // One content layer (0:0): since PR #633 a view must choose at least one current content layer.
    $diagramId = NetworkMapperService::createDiagram($conn, $ctxAdmin, ['title' => $prefix . ' map',
        'pages' => [['page_key' => 0, 'name' => 'ZZ page', 'sort' => 0]],
        'layers' => [['page_key' => 0, 'layer_key' => 0, 'name' => 'ZZ content', 'sort' => 0]]]);
    $ids['diagrams'][] = $diagramId;
    ok('POSITIVE CONTROL: the disposable map was created', $diagramId > 0);

    // Grants exist before the first restricted scope lookup (static per-process cache).
    $_SESSION['analyst_id'] = $restricted;
    $_SESSION['analyst_name'] = $prefix . ' Restricted';
    $ctxRestricted = ActorContext::fromSession($conn);
    ok('fixture control: the restricted actor has only the own-company grant', $ctxRestricted->companyScope === [$mine], json_encode($ctxRestricted->companyScope));

    // SLICE 1: company choices, at the service and real GET seams.
    $options = NetworkPortalService::options($conn, $ctxRestricted, $diagramId);
    $companyIds = array_map('intval', array_column($options['companies'], 'id'));
    ok('restricted options exclude the other company', !in_array($theirs, $companyIds, true), json_encode($companyIds));
    ok('POSITIVE CONTROL: restricted options retain the own company', in_array($mine, $companyIds, true), json_encode($companyIds));
    $adminOptions = NetworkPortalService::options($conn, $ctxAdmin, $diagramId);
    ok('POSITIVE CONTROL: all-company options retain the other company', in_array($theirs, array_map('intval', array_column($adminOptions['companies'], 'id')), true));

    $http = null;
    if ($BASE !== null) {
        $makeSession = function (int $analystId, string $name) use (&$sessionFiles): array {
            $sess = 'zznmps' . bin2hex(random_bytes(6));
            $token = bin2hex(random_bytes(16));
            $file = session_save_path() . '/sess_' . $sess;
            file_put_contents($file, 'analyst_id|i:' . $analystId . ';analyst_name|s:' . strlen($name) . ':"' . $name . '";csrf_token|s:' . strlen($token) . ':"' . $token . '";');
            $sessionFiles[] = $file;
            return [$sess, $token];
        };
        [$restrictedSess, $restrictedToken] = $makeSession($restricted, $prefix . ' Restricted');
        [$adminSess, $adminToken] = $makeSession($admin, $prefix . ' Admin');
        $http = function (string $method, string $path, array $session, ?array $json = null) use ($BASE): array {
            [$sess, $token] = $session;
            $ch = curl_init($BASE . $path);
            $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
                    CURLOPT_COOKIE => 'PHPSESSID=' . $sess,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $token]];
            if ($json !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($json);
            curl_setopt_array($ch, $opt);
            $body = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $body];
        };
        [$status, $body] = $http('GET', 'api/network-mapper/portal_views.php?diagram_id=' . $diagramId, [$restrictedSess, $restrictedToken]);
        $json = json_decode($body, true);
        $httpCompanies = array_map('intval', array_column($json['companies'] ?? [], 'id'));
        ok('HTTP GET: restricted options exclude the other company', $status === 200 && !in_array($theirs, $httpCompanies, true), "status={$status} ids=" . json_encode($httpCompanies));
        ok('HTTP GET: restricted options retain the own company', $status === 200 && in_array($mine, $httpCompanies, true), "status={$status}");
        [$status, $body] = $http('GET', 'api/network-mapper/portal_views.php?diagram_id=' . $diagramId, [$adminSess, $adminToken]);
        $json = json_decode($body, true);
        ok('HTTP GET: all-company control retains the other company', $status === 200 && in_array($theirs, array_map('intval', array_column($json['companies'] ?? [], 'id')), true), "status={$status}");
    } else {
        echo "  SKIP  HTTP GET checks (no base URL)\n";
    }

    // SLICE 2: visible, active People-group choices.
    $groupIds = array_map('intval', array_column($options['groups'], 'id'));
    ok('restricted options exclude the client-provider group', !in_array($gTheirs, $groupIds, true), json_encode($groupIds));
    ok('restricted options exclude the inactive group', !in_array($gInactive, $groupIds, true), json_encode($groupIds));
    ok('POSITIVE CONTROL: restricted options retain the visible active global group', in_array($gGlobal, $groupIds, true), json_encode($groupIds));
    $adminGroupIds = array_map('intval', array_column($adminOptions['groups'], 'id'));
    ok('POSITIVE CONTROL: all-company options retain the active client-provider group', in_array($gTheirs, $adminGroupIds, true), json_encode($adminGroupIds));
    ok('all-company options hide the inactive group', !in_array($gInactive, $adminGroupIds, true), json_encode($adminGroupIds));

    if ($http !== null) {
        [$status, $body] = $http('GET', 'api/network-mapper/portal_views.php?diagram_id=' . $diagramId, [$restrictedSess, $restrictedToken]);
        $json = json_decode($body, true);
        $httpGroups = array_map('intval', array_column($json['groups'] ?? [], 'id'));
        ok('HTTP GET: restricted options exclude the client-provider group', $status === 200 && !in_array($gTheirs, $httpGroups, true), "status={$status}");
        ok('HTTP GET: restricted options exclude the inactive group', $status === 200 && !in_array($gInactive, $httpGroups, true), "status={$status}");
        ok('HTTP GET: restricted options retain the visible active global group', $status === 200 && in_array($gGlobal, $httpGroups, true), "status={$status}");
        [$status, $body] = $http('GET', 'api/network-mapper/portal_views.php?diagram_id=' . $diagramId, [$adminSess, $adminToken]);
        $json = json_decode($body, true);
        $httpGroups = array_map('intval', array_column($json['groups'] ?? [], 'id'));
        ok('HTTP GET: all-company options retain the active client-provider group', $status === 200 && in_array($gTheirs, $httpGroups, true), "status={$status}");
        ok('HTTP GET: all-company options hide the inactive group', $status === 200 && !in_array($gInactive, $httpGroups, true), "status={$status}");
    } else {
        echo "  SKIP  HTTP People-group checks (no base URL)\n";
    }

    // SLICE 3: company/everyone save authorization, including groups-only refusal.
    $viewCount = function (string $label) use ($conn, $prefix): int {
        $st = $conn->prepare("SELECT COUNT(*) FROM network_diagram_portal_views WHERE name = ?");
        $st->execute([$prefix . ' ' . $label]);
        return (int)$st->fetchColumn();
    };
    $save = function (ActorContext $ctx, string $label, bool $everyone, array $companies, array $groups = []) use ($conn, $diagramId, $prefix): int {
        return NetworkPortalService::saveView($conn, $ctx, $diagramId, [
            'name' => $prefix . ' ' . $label, 'is_everyone' => $everyone ? 1 : 0,
            'companies' => $companies, 'groups' => $groups, 'layers' => ['0:0'],
        ]);
    };

    $error = $code(fn() => $save($ctxRestricted, 'service everyone', true, [$mine]));
    ok('restricted save refuses is_everyone', $error === 'forbidden', "code={$error}");
    ok('refused is_everyone leaves no view row', $viewCount('service everyone') === 0);
    $error = $code(fn() => $save($ctxRestricted, 'service theirs', false, [$theirs]));
    ok('restricted save refuses the other company', $error === 'forbidden', "code={$error}");
    ok('refused other company leaves no view row', $viewCount('service theirs') === 0);
    $error = $code(fn() => $save($ctxRestricted, 'service groups only', false, [], [$gGlobal]));
    ok('restricted save refuses a groups-only audience', $error === 'forbidden', "code={$error}");
    ok('refused groups-only audience leaves no view row', $viewCount('service groups only') === 0);
    ok('POSITIVE CONTROL: restricted save allows the own company', $save($ctxRestricted, 'service own', false, [$mine]) > 0);
    ok('POSITIVE CONTROL: all-company save allows is_everyone', $save($ctxAdmin, 'service admin everyone', true, []) > 0);

    if ($http !== null) {
        $postSave = function (array $session, string $label, bool $everyone, array $companies, array $groups = []) use ($http, $diagramId, $prefix): array {
            [$status, $body] = $http('POST', 'api/network-mapper/portal_views.php', $session, [
                'action' => 'save', 'diagram_id' => $diagramId,
                'view' => ['name' => $prefix . ' ' . $label, 'is_everyone' => $everyone ? 1 : 0,
                           'companies' => $companies, 'groups' => $groups, 'layers' => ['0:0']],
            ]);
            return [$status, json_decode($body, true)];
        };
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http everyone', true, [$mine]);
        ok('HTTP POST: restricted save refuses is_everyone', $status === 403 && ($json['code'] ?? null) === 'forbidden', "status={$status}");
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http theirs', false, [$theirs]);
        ok('HTTP POST: restricted save refuses the other company', $status === 403 && ($json['code'] ?? null) === 'forbidden', "status={$status}");
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http groups only', false, [], [$gGlobal]);
        ok('HTTP POST: restricted save refuses a groups-only audience', $status === 403 && ($json['code'] ?? null) === 'forbidden', "status={$status}");
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http own', false, [$mine]);
        ok('HTTP POST: restricted save allows the own company', $status === 200 && ($json['success'] ?? false) === true && ($json['id'] ?? 0) > 0, "status={$status}");
        [$status, $json] = $postSave([$adminSess, $adminToken], 'http admin everyone', true, []);
        ok('HTTP POST: all-company save allows is_everyone', $status === 200 && ($json['success'] ?? false) === true && ($json['id'] ?? 0) > 0, "status={$status}");
    } else {
        echo "  SKIP  HTTP POST save checks (no base URL)\n";
    }

    // SLICE 4: group ids on save, including update atomicity.
    $error = $code(fn() => $save($ctxRestricted, 'service client group', false, [$mine], [$gTheirs]));
    ok('restricted save refuses the client-provider group', $error === 'forbidden', "code={$error}");
    ok('refused client-provider group leaves no view row', $viewCount('service client group') === 0);
    $error = $code(fn() => $save($ctxRestricted, 'service inactive group', false, [$mine], [$gInactive]));
    ok('restricted save refuses the inactive group', $error === 'forbidden', "code={$error}");
    ok('refused inactive group leaves no view row', $viewCount('service inactive group') === 0);
    ok('POSITIVE CONTROL: restricted save allows the visible active global group', $save($ctxRestricted, 'service global group', false, [$mine], [$gGlobal]) > 0);
    ok('POSITIVE CONTROL: all-company save allows an active client-provider group', $save($ctxAdmin, 'service admin client group', false, [], [$gTheirs]) > 0);
    $error = $code(fn() => $save($ctxAdmin, 'service admin inactive', false, [], [$gInactive]));
    ok('all-company save refuses the inactive group', $error === 'forbidden', "code={$error}");
    ok('refused admin inactive group leaves no view row', $viewCount('service admin inactive') === 0);

    $unknownGroup = 987654321;
    $st = $conn->prepare("SELECT COUNT(*) FROM directory_groups WHERE id = ?");
    $st->execute([$unknownGroup]);
    ok('fixture control: the unknown group id is absent', (int)$st->fetchColumn() === 0);
    $error = $code(fn() => $save($ctxRestricted, 'service unknown group', false, [$mine], [$unknownGroup]));
    ok('restricted save refuses an unknown group id', $error === 'forbidden', "code={$error}");
    ok('refused unknown group leaves no view row', $viewCount('service unknown group') === 0);

    $ownViewId = $save($ctxRestricted, 'service own update', false, [$mine]);
    $error = $code(function () use ($conn, $ctxRestricted, $diagramId, $prefix, $ownViewId, $mine, $gTheirs): int {
        return NetworkPortalService::saveView($conn, $ctxRestricted, $diagramId, [
            'id' => $ownViewId, 'name' => $prefix . ' service own update', 'is_everyone' => 0,
            'companies' => [$mine], 'groups' => [$gTheirs], 'layers' => ['0:0'],
        ]);
    });
    ok('restricted update refuses a newly out-of-scope group', $error === 'forbidden', "code={$error}");
    $st = $conn->prepare("SELECT audience_type, audience_id FROM network_diagram_portal_audiences WHERE view_id = ? ORDER BY audience_type, audience_id");
    $st->execute([$ownViewId]);
    $stored = array_map(fn($r) => [$r['audience_type'], (int)$r['audience_id']], $st->fetchAll(PDO::FETCH_ASSOC));
    ok('refused update leaves the stored audience unchanged', $stored === [['company', $mine]], json_encode($stored));

    // Follow-ups on top of PR #634: the dialog is told whether "everyone" may be chosen, and a
    // limited analyst may not change or delete a view already aimed beyond their companies.
    ok('restricted options say everyone cannot be chosen', ($options['can_everyone'] ?? null) === false, json_encode($options['can_everyone'] ?? null));
    ok('POSITIVE CONTROL: all-company options say everyone can be chosen', ($adminOptions['can_everyone'] ?? null) === true);
    $st = $conn->prepare("SELECT id FROM network_diagram_portal_views WHERE name = ?");
    $st->execute([$prefix . ' service admin everyone']);
    $adminViewId = (int)$st->fetchColumn();
    $error = $code(function () use ($conn, $ctxRestricted, $diagramId, $prefix, $adminViewId, $mine): int {
        return NetworkPortalService::saveView($conn, $ctxRestricted, $diagramId, [
            'id' => $adminViewId, 'name' => $prefix . ' service admin everyone', 'is_everyone' => 0,
            'companies' => [$mine], 'groups' => [], 'layers' => ['0:0'],
        ]);
    });
    ok('restricted update refuses to re-aim an everyone view', $adminViewId > 0 && $error === 'forbidden', "id={$adminViewId} code={$error}");
    $error = $code(function () use ($conn, $ctxRestricted, $adminViewId): int { NetworkPortalService::deleteView($conn, $ctxRestricted, $adminViewId); return 0; });
    ok('restricted delete refuses an everyone view', $error === 'forbidden', "code={$error}");
    $st = $conn->prepare("SELECT is_everyone FROM network_diagram_portal_views WHERE id = ?");
    $st->execute([$adminViewId]);
    ok('the everyone view is still there and still for everyone', (int)$st->fetchColumn() === 1);

    // A stored audience can name both a company and People groups. The stored-view
    // check must apply the same group scope as saveView(), not just the company IDs.
    $mixedUpdateId = $save($ctxAdmin, 'service mixed stored update', false, [$mine], [$gTheirs]);
    $error = $code(function () use ($conn, $ctxRestricted, $diagramId, $prefix, $mixedUpdateId, $mine, $gGlobal): int {
        return NetworkPortalService::saveView($conn, $ctxRestricted, $diagramId, [
            'id' => $mixedUpdateId, 'name' => $prefix . ' service mixed stored update', 'is_everyone' => 0,
            'companies' => [$mine], 'groups' => [$gGlobal], 'layers' => ['0:0'],
        ]);
    });
    ok('restricted update refuses a stored out-of-scope group', $mixedUpdateId > 0 && $error === 'forbidden', "id={$mixedUpdateId} code={$error}");
    $st = $conn->prepare("SELECT audience_type, audience_id FROM network_diagram_portal_audiences WHERE view_id = ? ORDER BY audience_type, audience_id");
    $st->execute([$mixedUpdateId]);
    $stored = array_map(fn($r) => [$r['audience_type'], (int)$r['audience_id']], $st->fetchAll(PDO::FETCH_ASSOC));
    ok('refused mixed-view update leaves the stored audience unchanged', $stored === [['company', $mine], ['group', $gTheirs]], json_encode($stored));

    $mixedDeleteId = $save($ctxAdmin, 'service mixed stored delete', false, [$mine], [$gTheirs]);
    $error = $code(function () use ($conn, $ctxRestricted, $mixedDeleteId): int { NetworkPortalService::deleteView($conn, $ctxRestricted, $mixedDeleteId); return 0; });
    ok('restricted delete refuses a stored out-of-scope group', $mixedDeleteId > 0 && $error === 'forbidden', "id={$mixedDeleteId} code={$error}");
    ok('refused mixed-view delete leaves the view in place', $viewCount('service mixed stored delete') === 1);

    $allowedMixedId = $save($ctxRestricted, 'service allowed mixed', false, [$mine], [$gGlobal]);
    $error = $code(function () use ($conn, $ctxRestricted, $allowedMixedId): int { NetworkPortalService::deleteView($conn, $ctxRestricted, $allowedMixedId); return 0; });
    ok('POSITIVE CONTROL: restricted delete allows an in-scope company and visible group', $error === '' && $viewCount('service allowed mixed') === 0, "code={$error}");

    $error = $code(function () use ($conn, $ctxRestricted, $ownViewId): int { NetworkPortalService::deleteView($conn, $ctxRestricted, $ownViewId); return 0; });
    ok('POSITIVE CONTROL: restricted delete allows its own-company view', $error === '' && $viewCount('service own update') === 0, "code={$error}");

    if ($http !== null) {
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http client group', false, [$mine], [$gTheirs]);
        ok('HTTP POST: restricted save refuses the client-provider group', $status === 403 && ($json['code'] ?? null) === 'forbidden', "status={$status}");
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http inactive group', false, [$mine], [$gInactive]);
        ok('HTTP POST: restricted save refuses the inactive group', $status === 403 && ($json['code'] ?? null) === 'forbidden', "status={$status}");
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http global group', false, [$mine], [$gGlobal]);
        ok('HTTP POST: restricted save allows the visible active global group', $status === 200 && ($json['success'] ?? false) === true, "status={$status}");
        [$status, $json] = $postSave([$adminSess, $adminToken], 'http admin client group', false, [], [$gTheirs]);
        ok('HTTP POST: all-company save allows an active client-provider group', $status === 200 && ($json['success'] ?? false) === true, "status={$status}");
        [$status, $json] = $postSave([$adminSess, $adminToken], 'http admin inactive', false, [], [$gInactive]);
        ok('HTTP POST: all-company save refuses the inactive group', $status === 403 && ($json['code'] ?? null) === 'forbidden', "status={$status}");
        [$status, $json] = $postSave([$restrictedSess, $restrictedToken], 'http unknown group', false, [$mine], [$unknownGroup]);
        ok('HTTP POST: restricted save refuses an unknown group id', $status === 403 && ($json['code'] ?? null) === 'forbidden', "status={$status}");
    } else {
        echo "  SKIP  HTTP POST group checks (no base URL)\n";
    }

    // SLICE 5: payload() viewer filtering is preserved, not rewritten.
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('self_service_maps', '1')
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute();
    selfServicePortalSettings($conn, true);
    $companyView = $save($ctxAdmin, 'payload company', false, [$mine]);
    $payload = NetworkPortalService::payload($conn, $uMine, $companyView);
    ok('payload preserves own-company viewer access', ($payload['diagram']['id'] ?? null) === $diagramId);
    ok('payload preserves other-company viewer refusal', $code(fn() => NetworkPortalService::payload($conn, $uTheirs, $companyView)) === 'not_found');
    $groupView = $save($ctxAdmin, 'payload group', false, [], [$gGlobal]);
    $payload = NetworkPortalService::payload($conn, $uMine, $groupView);
    ok('payload preserves group-member access', ($payload['diagram']['id'] ?? null) === $diagramId);
    ok('payload preserves non-member refusal', $code(fn() => NetworkPortalService::payload($conn, $uTheirs, $groupView)) === 'not_found');

    // SLICE 6: all-company reach through a team is not a restricted audience.
    $_SESSION['analyst_id'] = $teamAnalyst;
    $_SESSION['analyst_name'] = $prefix . ' Team all-access';
    $ctxTeam = ActorContext::fromSession($conn);
    $teamScope = $ctxTeam->companyScope;
    $allTenantIds = array_map('intval', $conn->query("SELECT id FROM tenants")->fetchAll(PDO::FETCH_COLUMN));
    sort($teamScope); sort($allTenantIds);
    $ownFlag = (int)$conn->query("SELECT can_access_all_tenants FROM analysts WHERE id = {$teamAnalyst}")->fetchColumn();
    ok('fixture control: team membership alone reaches every company', $ownFlag === 0 && $teamScope === $allTenantIds, json_encode($teamScope));
    $teamOptions = NetworkPortalService::options($conn, $ctxTeam, $diagramId);
    ok('POSITIVE CONTROL: all-access team options retain the other company', in_array($theirs, array_map('intval', array_column($teamOptions['companies'], 'id')), true));
    $error = $code(fn() => $save($ctxTeam, 'team everyone', true, []));
    ok('all-access team save allows is_everyone', $error === '' && $viewCount('team everyone') === 1, "code={$error} rows=" . $viewCount('team everyone'));
    $error = $code(fn() => $save($ctxTeam, 'team groups only', false, [], [$gGlobal]));
    ok('all-access team save allows a groups-only audience', $error === '' && $viewCount('team groups only') === 1, "code={$error} rows=" . $viewCount('team groups only'));

    if ($http !== null) {
        [$teamSess, $teamToken] = $makeSession($teamAnalyst, $prefix . ' Team all-access');
        [$status, $body] = $http('GET', 'api/network-mapper/portal_views.php?diagram_id=' . $diagramId, [$teamSess, $teamToken]);
        $json = json_decode($body, true);
        ok('HTTP GET: all-access team options retain the other company', $status === 200 && in_array($theirs, array_map('intval', array_column($json['companies'] ?? [], 'id')), true), "status={$status}");
        [$status, $json] = $postSave([$teamSess, $teamToken], 'http team everyone', true, []);
        ok('HTTP POST: all-access team save allows is_everyone', $status === 200 && ($json['success'] ?? false) === true, "status={$status}");
        [$status, $json] = $postSave([$teamSess, $teamToken], 'http team groups only', false, [], [$gGlobal]);
        ok('HTTP POST: all-access team save allows a groups-only audience', $status === 200 && ($json['success'] ?? false) === true, "status={$status}");
    } else {
        echo "  SKIP  HTTP all-access-team checks (no base URL)\n";
    }
} catch (Throwable $e) {
    ok('no unexpected exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($sessionFiles as $file) @unlink($file);
    $sessionLeft = count(array_filter($sessionFiles, 'file_exists'));
    try {
        $conn->prepare("DELETE a FROM network_diagram_portal_audiences a JOIN network_diagram_portal_views v ON v.id = a.view_id WHERE v.name LIKE ?")->execute([$prefix . '%']);
        $conn->prepare("DELETE FROM network_diagram_portal_views WHERE name LIKE ?")->execute([$prefix . '%']);
        foreach ($ids['diagrams'] as $id) {
            try { NetworkMapperService::deleteDiagram($conn, $ctxAdmin, $id, true); }
            catch (Throwable $e) { $cleanupErrors[] = $e->getMessage(); }
        }
        $deleteIn('directory_group_members', 'group_id', $ids['groups']);
        $deleteIn('directory_groups', 'id', $ids['groups']);
        $deleteIn('auth_providers', 'id', $ids['providers']);
        $deleteIn('users', 'id', $ids['users']);
        foreach (['analyst_modules', 'analyst_tenant_access', 'analyst_teams'] as $table) $deleteIn($table, 'analyst_id', $ids['analysts']);
        $deleteIn('analysts', 'id', $ids['analysts']);
        $deleteIn('teams', 'id', $ids['teams']);
        $deleteIn('tenants', 'id', $ids['tenants']);
        if ($settingBefore === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'self_service_maps'");
        else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'self_service_maps'")->execute([$settingBefore]);
    } catch (Throwable $e) {
        $cleanupErrors[] = $e->getMessage();
    }
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM network_diagrams WHERE title LIKE '{$prefix}%')
                                    + (SELECT COUNT(*) FROM network_diagram_portal_views WHERE name LIKE '{$prefix}%')
                                    + (SELECT COUNT(*) FROM tenants WHERE name LIKE '{$prefix}%')
                                    + (SELECT COUNT(*) FROM analysts WHERE username LIKE '{$prefix}%')
                                    + (SELECT COUNT(*) FROM teams WHERE name LIKE '{$prefix}%')
                                    + (SELECT COUNT(*) FROM auth_providers WHERE display_name LIKE '{$prefix}%')
                                    + (SELECT COUNT(*) FROM directory_groups WHERE display_name LIKE '{$prefix}%')
                                    + (SELECT COUNT(*) FROM users WHERE email LIKE '{$prefix}%')")->fetchColumn();
    echo "\nTidy: zz_rows={$left}, cleanup_errors=" . count($cleanupErrors) . ", session_files={$sessionLeft}\n";
    if ($left > 0 || $cleanupErrors || $sessionLeft > 0) $fail++;
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
