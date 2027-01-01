<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #505 stage 3: access services on the portal - My access and Services I own.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/access-portal.php
 *
 * Through api/self-service/access.php, signed in on the portal as a member, the owner
 * and the owner's line manager, over ZZ people, a ZZ team and ZZ "by hand" services
 * removed at the end:
 *   - My access lists the person's own access; giving it up follows the service's
 *     choice: straight away, the owner approves, or a catalogue item;
 *   - Keep at least N sends a removal that would go below it to the owner;
 *   - the owner sees their services, members and waiting requests, approves or rejects;
 *     adds and removes people - at once, or after the line manager's second approval;
 *   - nobody reaches access, services or requests that are not theirs.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/access_portal.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }
echo "Access services on the portal (GH #505 stage 3)\n";
if (!AccessPortal::ready($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$tag = 'ZZ505c' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$analyst = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($analyst, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => [], 'tenants' => []];
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$person = function (string $n, ?int $manager = null) use ($conn, $tag, $tenant, &$made) {
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id, manager_id) VALUES (?, ?, 1, ?, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $tenant, $manager]);
    return $made['users'][] = (int)$conn->lastInsertId();
};
$as = function (int $who, ?array $post = null, string $q = '') use ($url, $sessDir, &$sessions): array {
    if (!isset($sessions[$who])) {
        $sid = 'zz505c' . $who . bin2hex(random_bytes(4)); $csrf = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $who . ';ss_user_name|s:2:"zz";csrf_token|s:64:"' . $csrf . '";');
        $sessions[$who] = [$sid, $csrf];
    }
    [$sid, $csrf] = $sessions[$who];
    $ch = curl_init("$url/api/self-service/access.php" . ($q !== '' ? "?$q" : ''));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$grantOf = function (int $svc, int $user) use ($conn) {
    $s = $conn->prepare("SELECT * FROM access_grants WHERE service_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1");
    $s->execute([$svc, $user]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};
$activeGrant = function (int $svc, int $user) use ($conn) {
    $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_datetime) VALUES (?, ?, 'active', 'analyst', UTC_TIMESTAMP())")->execute([$svc, $user]);
    return (int)$conn->lastInsertId();
};

try {
    $boss = $person('boss'); $owner = $person('owner', $boss); $ana = $person('ana'); $ben = $person('ben'); $cat = $person('cat');
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $svc = function (string $n, array $extra) use ($actor, $tenant, $owner, $team, &$made, $tag) {
        return $made['services'][] = AccessServicesService::save($GLOBALS['conn'], $actor, $extra + ['name' => "$tag $n", 'tenant_id' => $tenant, 'owner_user_id' => $owner,
            'groups' => [['method' => 'manual', 'label' => "$n share", 'manual_team_id' => $team]]]);
    };
    $free = $svc('Free', ['removal_mode' => 'none']);
    $owned = $svc('Finance', ['removal_mode' => 'owner', 'min_members' => 1, 'owner_change_mode' => 'immediate']);
    $strict = $svc('Payroll', ['removal_mode' => 'none', 'owner_change_mode' => 'manager']);
    $gFree = $activeGrant($free, $ana); $gFin = $activeGrant($owned, $ana); $gFinBen = $activeGrant($owned, $ben); $gPay = $activeGrant($strict, $ana);

    echo "\n- My access\n";
    $r = $as($ana, null, 'view=mine');
    $names = array_column($r['access'] ?? [], 'name');
    ok('lists the person\'s own access', count(array_filter($names, fn($n) => str_starts_with($n, $tag))) === 3, $names);
    ok('...and nobody else\'s', count(array_filter(array_column($as($cat, null, 'view=mine')['access'] ?? [], 'name'), fn($n) => str_starts_with($n, $tag))) === 0);
    $r = $as($ana, ['action' => 'give_up', 'grant_id' => $gFree, 'reason' => 'Do not need it']);
    ok('no approval: giving it up happens straight away', !empty($r['done']) && in_array($grantOf($free, $ana)['state'] ?? '', ['removing', 'removed'], true), $r);
    $r = $as($ana, ['action' => 'give_up', 'grant_id' => $gFin, 'reason' => 'Moved team']);
    ok('owner approves: it waits for the owner', !empty($r['pending']) && ($grantOf($owned, $ana)['state'] ?? '') === 'active', $r);
    ok('someone else\'s access cannot be given up', empty($as($cat, ['action' => 'give_up', 'grant_id' => $gFinBen, 'reason' => 'x'])['success']));

    echo "\n- Services I own\n";
    $r = $as($owner, null, 'view=owned');
    $fin = array_values(array_filter($r['services'] ?? [], fn($s) => $s['id'] === $owned))[0] ?? null;
    ok('the owner sees their services, members and the waiting request', $fin && count($fin['members']) === 2 && count($fin['requests']) === 1, $fin);
    ok('...a person who owns nothing sees none', count(array_filter($as($ana, null, 'view=owned')['services'] ?? [], fn($s) => str_starts_with($s['name'], $tag))) === 0);
    $req = (int)($fin['requests'][0]['id'] ?? 0);
    ok('only the owner may decide it', empty($as($cat, ['action' => 'decide', 'request_id' => $req, 'approve' => true])['success']));
    // Ben is the only member left once Ana goes: Keep at least 1 still allows Ana's removal (2 -> 1).
    $r = $as($owner, ['action' => 'decide', 'request_id' => $req, 'approve' => true, 'note' => 'OK']);
    ok('approved: the removal starts', !empty($r['success']) && in_array($grantOf($owned, $ana)['state'] ?? '', ['removing', 'removed'], true), $r);
    $r = $as($owner, ['action' => 'owner_remove', 'service_id' => $owned, 'grant_id' => $gFinBen, 'reason' => 'Leaving']);
    ok('Keep at least: the owner cannot remove the last member', empty($r['success']) && ($r['code'] ?? '') === 'min_members', $r);
    $r = $as($owner, null, 'view=people&service=' . $owned . '&q=' . rawurlencode("$tag cat"));
    ok('Add finds people of the service\'s company', ($r['people'][0]['id'] ?? 0) === $cat, $r);
    $r = $as($owner, ['action' => 'owner_add', 'service_id' => $owned, 'user_id' => $cat, 'reason' => 'Joined']);
    ok('the owner adds someone - straight away on this service', !empty($r['done']) && in_array($grantOf($owned, $cat)['state'] ?? '', ['adding', 'active'], true)
        && ($grantOf($owned, $cat)['source'] ?? '') === 'owner', $r);
    ok('nobody adds to a service they do not own', empty($as($cat, ['action' => 'owner_add', 'service_id' => $owned, 'user_id' => $cat])['success']));
    $r = $as($owner, ['action' => 'owner_add', 'service_id' => $owned, 'user_id' => $owner, 'reason' => 'Me']);
    ok('the owner cannot give themselves access with nobody else deciding (without the rule: granted)', empty($r['success']) && ($r['code'] ?? '') === 'self_add' && !$grantOf($owned, $owner), $r);
    $gone = $person('gone');
    $conn->exec("UPDATE users SET is_active = 0 WHERE id = $gone");
    $r = $as($owner, ['action' => 'owner_add', 'service_id' => $owned, 'user_id' => $gone, 'reason' => 'x']);
    ok('...nor add someone Add would not offer (here: marked as left)', empty($r['success']) && !$grantOf($owned, $gone), $r);
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag other company"]);
    $otherCo = $made['tenants'][] = (int)$conn->lastInsertId();
    {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.far@example.invalid", "$tag far", $otherCo]);
        $far = $made['users'][] = (int)$conn->lastInsertId();
        $r = $as($owner, ['action' => 'owner_add', 'service_id' => $owned, 'user_id' => $far, 'reason' => 'x']);
        ok('...nor someone of another company', empty($r['success']) && !$grantOf($owned, $far), $r);
    }

    echo "\n- A second approval\n";
    $r = $as($owner, ['action' => 'owner_add', 'service_id' => $strict, 'user_id' => $ben, 'reason' => 'Needs payroll']);
    ok('needs the line manager: the add waits', !empty($r['pending']) && !($grantOf($strict, $ben)), $r);
    $mine = $as($boss, null, 'view=mine');
    $req2 = (int)($mine['approvals'][0]['id'] ?? 0);
    ok('the manager sees it on My access', $req2 > 0 && ($mine['approvals'][0]['person'] ?? '') === "$tag ben", $mine['approvals'] ?? $mine);
    ok('...the owner cannot decide their own change', empty($as($owner, ['action' => 'decide', 'request_id' => $req2, 'approve' => true])['success']));
    $r = $as($boss, ['action' => 'decide', 'request_id' => $req2, 'approve' => false, 'note' => 'Not this month']);
    ok('rejected: nothing changes', ($r['state'] ?? '') === 'rejected' && !($grantOf($strict, $ben)), $r);
    $conn->exec("UPDATE users SET manager_id = NULL WHERE id = $owner");
    $r = $as($owner, ['action' => 'owner_add', 'service_id' => $strict, 'user_id' => $ben, 'reason' => 'x']);
    ok('no manager on record: said so, nothing waits for nobody', empty($r['success']) && ($r['code'] ?? '') === 'no_manager', $r);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $tasks = $conn->query("SELECT task_id FROM access_changes WHERE service_id IN ($svcs) AND task_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach (["DELETE FROM access_requests WHERE service_id IN ($svcs)", "DELETE FROM access_changes WHERE service_id IN ($svcs)", "DELETE FROM access_grants WHERE service_id IN ($svcs)",
              "DELETE FROM access_service_groups WHERE service_id IN ($svcs)", "DELETE FROM notifications WHERE entity_type = 'access_service' AND entity_id IN ($svcs)",
              "DELETE FROM access_services WHERE id IN ($svcs)"] as $sql) { try { $conn->exec($sql); } catch (Throwable $e) { echo "  (cleanup: {$e->getMessage()})\n"; } }
    if ($tasks) {
        $t = $in($tasks);
        foreach (['task_history', 'task_comments'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE task_id IN ($t)"); } catch (Throwable $e) {} }
        try { $conn->exec("DELETE FROM notifications WHERE entity_type = 'task' AND entity_id IN ($t)"); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM tasks WHERE id IN ($t)");
    }
    $conn->exec("DELETE FROM teams WHERE id IN (" . $in($made['teams']) . ")");
    $conn->exec("UPDATE users SET manager_id = NULL WHERE id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM tenants WHERE id IN (" . $in($made['tenants']) . ")");
    foreach ($sessions as [$sid]) @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM users WHERE email LIKE '$tag.%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
