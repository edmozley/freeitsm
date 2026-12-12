<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Access, stage 3 (Access-Module-Design): sensitivity, leavers, Watchtower, Report Packs, MCP.
 *
 *   - SENSITIVITY: a new service starts at Access -> Settings' "A new service starts as"; high
 *     means a reason is always needed to keep someone and Keep everyone is never offered (each
 *     its own setting), and medium is unchanged
 *   - LEAVERS: someone whose account is no longer active and still holds access is listed with
 *     each service; Remove takes all of it away through the normal removal; an active person
 *     is refused
 *   - WATCHTOWER: the Access card's counts move with the fixtures
 *   - REPORT PACKS: the four Access blocks run; an analyst with the Access module but without
 *     "Manage access services" is refused them (the per-block capability)
 *   - MCP: access_overview is registered, needs the capability, and answers with counts - never
 *     a person's name
 *
 * ZZ fixtures (people, an analyst, a team, services, a review) removed afterwards; settings put back.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/access-stage3.php
 *
 * @wiki Access-Services-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/service_context.php';
require_once 'includes/services/access_reviews.php';
require_once 'includes/report_packs/blocks.php';
require_once 'includes/mcp/tools.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}
/** The ServiceError message a call throws, or '' when it does not throw. */
function refused(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'refused'; } }

echo "\nAccess stage 3\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
if (!AccessServicesService::sensColReady($conn) || !AccessReviewsService::ready($conn)) exit("Run Database Verification first.\n");

$tag = 'ZZs3' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => [], 'campaigns' => [], 'analysts' => []];
$savedSettings = [];
foreach (array_keys(AccessReviewsService::DEFAULTS) as $k) {
    $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]);
    $v = $s->fetchColumn(); $savedSettings[$k] = $v === false ? null : $v;
}
$set = function (array $kv) use ($conn) {
    foreach ($kv as $k => $v) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};

try {
    $set(AccessReviewsService::DEFAULTS);
    $person = function (string $n, int $active = 1) use ($conn, $tag, $tenant, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, ?, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $active, $tenant]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $owner = $person('owner'); $stays = $person('stays'); $leaver = $person('leaver', 0);
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $svc = function (string $n, ?string $sens) use ($conn, $actor, $tag, $tenant, $team, $owner, &$made): int {
        $in = ['name' => "$tag $n", 'tenant_id' => $tenant, 'owner_user_id' => $owner, 'groups' => [['method' => 'manual', 'label' => "$tag $n group", 'manual_team_id' => $team]]];
        if ($sens !== null) $in['sensitivity'] = $sens;
        return $made['services'][] = AccessServicesService::save($conn, $actor, $in);
    };
    $sensOf = fn(int $id) => AccessReviewsService::sensitivityOf($conn, $id);
    $grant = function (int $sid, int $uid, string $when = '-100 days') use ($conn): int {
        $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_datetime) VALUES (?, ?, 'active', 'analyst', ?)")
             ->execute([$sid, $uid, gmdate('Y-m-d H:i:s', strtotime($when))]);
        return (int)$conn->lastInsertId();
    };

    echo "\nSensitivity\n";
    $plain = $svc('Plain', null);
    ok('a new service starts at medium by default', $sensOf($plain) === 'medium');
    $set(['access_new_sensitivity' => 'high']);
    $starts = $svc('Starts high', null);
    ok("...and at Access -> Settings' choice once it is changed", $sensOf($starts) === 'high');
    $set(['access_new_sensitivity' => 'medium']);
    ok('an unknown sensitivity is refused', refused(fn() => AccessServicesService::save($conn, $actor, ['id' => $plain, 'sensitivity' => 'extreme'])) !== '');
    $priv = $svc('Payroll', 'high');
    $out = AccessServicesService::load($conn, $actor, $priv);
    ok('the service reads back as high', ($out['sensitivity'] ?? null) === 'high');

    $S = AccessReviewsService::settings($conn);
    ok('high: a reason is needed to keep, even with the general setting off', AccessReviewsService::reasonKeepNeeded($S, 'high') && !AccessReviewsService::reasonKeepNeeded($S, 'medium'));
    $set(['access_review_keep_all' => '1']);
    $S = AccessReviewsService::settings($conn);
    ok('high: Keep everyone is never offered, medium is', !AccessReviewsService::keepAllAllowed($S, 'high') && AccessReviewsService::keepAllAllowed($S, 'medium'));
    $set(['access_high_no_keep_all' => '0', 'access_high_reason_keep' => '0']);
    $S = AccessReviewsService::settings($conn);
    ok('...each is its own setting, and can be switched off', AccessReviewsService::keepAllAllowed($S, 'high') && !AccessReviewsService::reasonKeepNeeded($S, 'high'));
    $set(['access_high_no_keep_all' => '1', 'access_high_reason_keep' => '1']);

    // Through a real review: Keep without a reason is refused on the high service, and Keep everyone too.
    $grant($priv, $stays);
    $cid = $made['campaigns'][] = AccessReviewsService::start($conn, [$priv], 14, $admin, false, "$tag review");
    $item = (int)$conn->query("SELECT id FROM access_review_items WHERE campaign_id = $cid")->fetchColumn();
    $dec = (int)$conn->query("SELECT id FROM access_review_decisions WHERE item_id = $item AND user_id = $stays")->fetchColumn();
    ok('in a review of the high service, Keep without a reason is refused', refused(fn() => AccessReviewsService::decide($conn, $dec, 'keep', '', ['user' => $owner])) !== '');
    ok('...and Keep everyone is refused', refused(fn() => AccessReviewsService::keepAll($conn, $item, ['user' => $owner])) !== '');
    ok('...the review screen is told so', AccessReviewsService::loadItem($conn, $item)['item']['sensitivity'] === 'high');
    AccessReviewsService::decide($conn, $dec, 'keep', 'Runs payroll', ['user' => $owner]);
    ok('...and Keep with a reason works', $conn->query("SELECT decision FROM access_review_decisions WHERE id = $dec")->fetchColumn() === 'keep');

    echo "\nLeavers\n";
    $before = AccessServicesService::watchtower($conn);
    $gl1 = $grant($priv, $leaver, '-2 days');
    $gl2 = $grant($plain, $leaver);
    $mine = array_values(array_filter(AccessServicesService::leaversHolding($conn, $actor), fn($p) => $p['user_id'] === $leaver));
    ok('a leaver still holding access is listed, with each service', count($mine) === 1 && count($mine[0]['services']) === 2, $mine);
    $w = AccessServicesService::watchtower($conn);
    ok('Watchtower counts the leaver', $w['leavers'] === $before['leavers'] + 1, [$before['leavers'], $w['leavers']]);
    ok('...and the privileged access given this week', $w['privileged_new'] >= $before['privileged_new'] + 1, [$before['privileged_new'], $w['privileged_new']]);
    ok('Remove all is refused for someone still active', refused(fn() => AccessServicesService::removeAllFor($conn, $actor, $stays, 'x')) !== '');
    $r = AccessServicesService::removeAllFor($conn, $actor, $leaver, 'Has left');
    $states = $conn->query("SELECT state, removal_source, removed_reason FROM access_grants WHERE id IN ($gl1, $gl2)")->fetchAll(PDO::FETCH_ASSOC);
    ok('Remove all starts one removal per service, through the normal path', $r['started'] === 2 && count(array_filter($states, fn($x) => $x['state'] === 'removing' && $x['removed_reason'] === 'Has left')) === 2, [$r, $states]);
    ok('...and the leaver is no longer listed as holding active access', !array_filter(AccessServicesService::leaversHolding($conn, $actor), fn($p) => $p['user_id'] === $leaver));

    echo "\nReport Packs\n";
    $criteria = ['range' => ['preset' => 'last_30_days'], 'tenant' => 'active'];
    foreach (['access.kpis', 'access.trend', 'access.reviews', 'access.privileged'] as $h) {
        $d = rpBlockData($conn, $admin, $h, [], $criteria);
        ok("$h runs ({$d['kind']})", in_array($d['kind'], ['kpi', 'chart', 'table'], true));
    }
    $p = rpBlockData($conn, $admin, 'access.privileged', ['limit' => 2000], $criteria);
    ok('the privileged access table lists our high-sensitivity holder', (bool)array_filter($p['rows'], fn($x) => $x['person'] === "$tag stays"), count($p['rows']));
    // An analyst with the Access module but not the permission.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                    VALUES (?, '!', 'ZZ no cap', ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(["{$tag}nocap", strtolower("{$tag}nocap@example.invalid")]);
    $noCap = $made['analysts'][] = (int)$conn->lastInsertId();
    ok('CONTROL: that analyst can open the Access module', analystCanAccessModule($conn, $noCap, 'access'));
    ok('...but is refused the Access blocks without "Manage access services"', refused(fn() => rpBlockData($conn, $noCap, 'access.privileged', [], $criteria)) !== '');
    ok('...and they are not offered in the designer', !rpBlockAllowed($conn, $noCap, rpHandlers()['access.kpis']));

    echo "\nMCP\n";
    $t = mcpTools();
    ok('access_overview: Access module, the capability, company safe', ($t['access_overview']['module'] ?? '') === 'access' && ($t['access_overview']['capability'] ?? '') === 'access.services' && !empty($t['access_overview']['company_safe']));
    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];
    ok('not offered to an analyst without the permission', !mcpToolAllowed($conn, $key($noCap, null), $t['access_overview']));
    $txt = mcpToolAccessOverview($conn, [], $admin, $key($admin, null));
    // Our ZZ review finished when its one person was kept, so it is not in the open list.
    ok('it answers with counts, and the open reviews (or that none is open)', str_contains($txt, 'access service(s)')
        && (str_contains($txt, 'Open reviews:') || str_contains($txt, 'No access review is open.')) && !str_contains($txt, "$tag review"), $txt);
    ok('...and never a person\'s name', !str_contains($txt, "$tag stays") && !str_contains($txt, "$tag leaver") && !str_contains($txt, "$tag owner"), $txt);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $conn->exec("DELETE FROM access_review_decisions WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_review_items WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_review_campaigns WHERE id IN (" . $in($made['campaigns']) . ")");
    $conn->exec("DELETE FROM access_audit WHERE service_id IN ($svcs)");
    $tasks = $conn->query("SELECT task_id FROM access_changes WHERE service_id IN ($svcs) AND task_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    if ($tasks) {
        $tl = $in($tasks);
        foreach (['task_history', 'task_comments', 'task_audit'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE task_id IN ($tl)"); } catch (Throwable $e) {} }
        try { $conn->exec("DELETE FROM notifications WHERE entity_type = 'task' AND entity_id IN ($tl)"); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM tasks WHERE id IN ($tl)");
    }
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    $conn->exec('DELETE FROM teams WHERE id IN (' . $in($made['teams']) . ')');
    $conn->exec('DELETE FROM users WHERE id IN (' . $in($made['users']) . ')');
    $conn->exec('DELETE FROM analysts WHERE id IN (' . $in($made['analysts']) . ')');
    foreach ($savedSettings as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
