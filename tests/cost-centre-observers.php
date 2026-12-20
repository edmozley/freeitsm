<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Observers on a cost centre (7.1) - CostCentresService::setObservers(), observeAllGroups(),
 * observedCostCentreIds() and api/system/cost_centres.php.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/cost-centre-observers.php
 *
 * Tree: RESEARCH (child RESEARCH-LAB) and FUNDING. Groups: Research (a portal user and an
 * analyst), Funding, Controlling, and Old (switched off).
 *   - a cost centre takes several observer groups; an observer of a parent sees its children;
 *   - one cost centre can be observed by two groups at once (AND as well as OR);
 *   - a member of an observe-all group sees every cost centre (null);
 *   - someone in no group sees none; a switched-off group counts for nothing and cannot be added;
 *   - groups hold analysts or portal users - both are looked up;
 *   - the endpoint lists the observers and saves them and the observe-all groups.
 * ZZOBS rows, deleted in finally; the observe-all setting put back.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
function refusal(callable $fn): ?string { try { $fn(); return null; } catch (ServiceError $e) { return $e->getMessage(); } }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/services/cost_centres.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!CostCentresService::observersReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZOBS', 'is_admin' => 1];
$actor = ActorContext::fromSession($conn);
$tenant = getDefaultTenantId($conn);
$tag = strtoupper(bin2hex(random_bytes(2)));
$ccs = []; $groups = []; $users = [];
$settingBefore = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'cost_centre_observe_all_groups'")->fetchColumn();

try {
    $cc = function (string $code, ?int $parent) use ($conn, $tenant, $tag, &$ccs) {
        $conn->prepare("INSERT INTO cost_centres (tenant_id, code, name, parent_id, is_active) VALUES (?, ?, ?, ?, 1)")->execute([$tenant, "ZZOBS-$code-$tag", "ZZOBS $code", $parent]);
        return $ccs[] = (int)$conn->lastInsertId();
    };
    $research = $cc('RESEARCH', null); $lab = $cc('LAB', $research); $funding = $cc('FUNDING', null);
    $group = function (string $name, int $active = 1) use ($conn, $tag, &$groups) {
        $conn->prepare("INSERT INTO knowledge_user_groups (name, is_active) VALUES (?, ?)")->execute(["ZZOBS $name $tag", $active]);
        return $groups[] = (int)$conn->lastInsertId();
    };
    $gResearch = $group('Research'); $gFunding = $group('Funding'); $gControl = $group('Controlling'); $gOld = $group('Old', 0);
    $user = function (string $name) use ($conn, $tag, &$users) {
        $conn->prepare("INSERT INTO users (email, display_name, is_active) VALUES (?, ?, 1)")->execute([strtolower("zzobs-$name-$tag@example.test"), "ZZOBS $name"]);
        return $users[] = (int)$conn->lastInsertId();
    };
    $uResearch = $user('research'); $uFunding = $user('funding'); $uControl = $user('control'); $uNobody = $user('nobody'); $uOld = $user('old');
    $member = fn(int $g, string $type, int $id) => $conn->prepare("INSERT INTO knowledge_user_group_members (group_id, member_type, member_id) VALUES (?, ?, ?)")->execute([$g, $type, $id]);
    $member($gResearch, 'user', $uResearch); $member($gResearch, 'analyst', $admin);
    $member($gFunding, 'user', $uFunding); $member($gControl, 'user', $uControl); $member($gOld, 'user', $uOld);

    echo "\nObservers on a cost centre\n";
    CostCentresService::setObservers($conn, $actor, $research, [$gResearch]);
    CostCentresService::setObservers($conn, $actor, $funding, [$gResearch, $gFunding]);   // both teams watch FUNDING
    $obs = CostCentresService::observers($conn, [$research, $funding]);
    check('a cost centre takes several observer groups', count($obs[$funding] ?? []) === 2 && count($obs[$research] ?? []) === 1, json_encode($obs));
    check('a switched-off group cannot be added', refusal(fn() => CostCentresService::setObservers($conn, $actor, $research, [$gResearch, $gOld])) !== null);
    check('...and nothing changed when it was refused', count(CostCentresService::observers($conn, [$research])[$research] ?? []) === 1);

    echo "\nWho observes what\n";
    $mine = fn(string $type, int $id) => CostCentresService::observedCostCentreIds($conn, $type, $id);
    $r = $mine('user', $uResearch);
    check('Research sees RESEARCH, the LAB beneath it, and FUNDING (it observes that too)', $r === (function ($a) { sort($a); return $a; })([$research, $lab, $funding]), json_encode($r));
    check('Funding sees FUNDING only (AND: one cost centre, two teams)', $mine('user', $uFunding) === [$funding], json_encode($mine('user', $uFunding)));
    check('an analyst in a group counts as well as a portal user', $mine('analyst', $admin) === $r, json_encode($mine('analyst', $admin)));
    check('someone in no group observes nothing', $mine('user', $uNobody) === []);
    $conn->prepare("INSERT IGNORE INTO cost_centre_observers (cost_centre_id, group_id) VALUES (?, ?)")->execute([$funding, $gOld]);
    check('a switched-off group counts for nothing', $mine('user', $uOld) === [], json_encode($mine('user', $uOld)));
    check('control: Controlling sees nothing until it observes all', $mine('user', $uControl) === []);
    CostCentresService::setObserveAllGroups($conn, [$gControl, 999999999]);
    check('the observe-all list drops a group that does not exist', CostCentresService::observeAllGroups($conn) === [$gControl], json_encode(CostCentresService::observeAllGroups($conn)));
    check('a member of an observe-all group sees every cost centre (null)', $mine('user', $uControl) === null);

    echo "\nRemoving\n";
    CostCentresService::setObservers($conn, $actor, $funding, [$gFunding]);
    check('Research no longer sees FUNDING', !in_array($funding, $mine('user', $uResearch) ?? [], true), json_encode($mine('user', $uResearch)));
    $conn->prepare("DELETE FROM knowledge_user_groups WHERE id = ?")->execute([$gFunding]);
    check('deleting a group takes its observer rows with it', (int)$conn->query("SELECT COUNT(*) FROM cost_centre_observers WHERE group_id = $gFunding")->fetchColumn() === 0);

    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base !== '') {
        echo "\nThe endpoint\n";
        $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        $sid = 'zzobs' . bin2hex(random_bytes(6)); $tok = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"ZZOBS";is_admin|i:1;csrf_token|s:64:"' . $tok . '";');
        $call = function (string $method, string $q, ?array $body = null) use ($base, $sid, $tok) {
            $ch = curl_init("$base/api/system/cost_centres.php$q");
            $h = ['X-CSRF-Token: ' . $tok];
            if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
            return json_decode((string)curl_exec($ch), true) ?: [];
        };
        $l = $call('GET', '?action=list&company_id=' . $tenant);
        $row = array_values(array_filter($l['cost_centres'] ?? [], fn($c) => $c['id'] === $research))[0] ?? [];
        check('the list carries each cost centre\'s observers and the observe-all groups', ($row['observers'][0]['id'] ?? 0) === $gResearch && ($l['observe_all'] ?? null) === [$gControl], json_encode([$row['observers'] ?? null, $l['observe_all'] ?? null]));
        $s = $call('POST', '?action=save', ['action' => 'save', 'id' => $lab, 'company_id' => $tenant, 'code' => "ZZOBS-LAB-$tag", 'name' => 'ZZOBS LAB', 'observer_group_ids' => [$gControl]]);
        check('saving the dialog sets the observers', !empty($s['success']) && array_column(CostCentresService::observers($conn, [$lab])[$lab] ?? [], 'id') === [$gControl], json_encode($s));
        $a = $call('POST', '?action=observe_all', ['action' => 'observe_all', 'group_ids' => []]);
        check('the observe-all groups can be cleared', !empty($a['success']) && CostCentresService::observeAllGroups($conn) === []);
        @unlink("$sessDir/sess_$sid");
    }
} finally {
    foreach ($ccs as $id) $conn->exec("UPDATE cost_centres SET parent_id = NULL WHERE id = " . (int)$id);
    foreach (array_reverse($ccs) as $id) $conn->exec("DELETE FROM cost_centres WHERE id = " . (int)$id);
    foreach ($groups as $g) { $conn->exec("DELETE FROM knowledge_user_group_members WHERE group_id = " . (int)$g); $conn->exec("DELETE FROM knowledge_user_groups WHERE id = " . (int)$g); }
    foreach ($users as $u) $conn->exec("DELETE FROM users WHERE id = " . (int)$u);
    if ($settingBefore === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'cost_centre_observe_all_groups'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'cost_centre_observe_all_groups'")->execute([$settingBefore]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM cost_centres WHERE code LIKE 'ZZOBS-%'")->fetchColumn() + (int)$conn->query("SELECT COUNT(*) FROM knowledge_user_groups WHERE name LIKE 'ZZOBS %'")->fetchColumn();
    check('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
