<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. Writes ZZ574 people, groups, a team, an access
   service, items and requests, and removes them in its finally block. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Access approvers, and changes that need an approved request (GH #574).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/access-approvers.php
 *
 *   - a service keeps its access approvers - people (same company, active) and people groups;
 *   - "The access service's approvers" step: any approver decides (a person, or anyone in an
 *     approver group); never the requester or the person it is for; with none who can, the
 *     service's deputy covers; with no deputy either, nobody (fallback / Stuck);
 *   - end to end: the request waits on the approvers, one decides on the portal, access given;
 *     approvers get the portal Approvals tab, and nothing of the owner's (Services I own);
 *   - Changes need an approved request: the owner's Add waits for an approver (never the
 *     owner), an approver decides it, access given; an analyst's direct add is refused; an
 *     emergency add needs the Access umbrella and a reason, lands on the audit trail and on
 *     the owner's portal bell.
 *
 * @wiki Access-Services
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/access_services.php';
require_once __DIR__ . '/../includes/services/access_portal.php';
require_once __DIR__ . '/../includes/services/forms.php';
require_once __DIR__ . '/../includes/catalogue_approvals.php';
require_once __DIR__ . '/../includes/catalogue_approval_people.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}
function refusedMsg(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage(); } }

echo "\nAccess approvers (GH #574)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "  SKIPPED - set FREEITSM_TEST_DATABASE.\n"; exit(0); }
if (!AccessServicesService::approversReady($conn) || !cataloguePeopleAvailable($conn)) { echo "  SKIPPED - run Database Verification first.\n"; exit(0); }
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$tag = 'ZZ574' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => [], 'forms' => [], 'subs' => [], 'groups' => [], 'tenants' => [], 'analysts' => [], 'roles' => [], 'sessions' => []];
$mailbox = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'forms_approval_mailbox_id'")->fetchColumn();

$person = function (string $n, ?int $t = null) use ($conn, $tag, $tenant, &$made) {
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $t ?? $tenant]);
    return $made['users'][] = (int)$conn->lastInsertId();
};

try {
    catalogueApprovalSettingSave($conn, 'forms_approval_mailbox_id', '');
    $owner = $person('owner'); $deputy = $person('deputy'); $cfo = $person('cfo'); $board1 = $person('board1'); $board2 = $person('board2');
    $head = $person('head'); $staff = $person('staff');
    $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Else", strtolower($tag) . '-else']);
    $made['tenants'][] = $t2 = (int)$conn->lastInsertId();
    $foreign = $person('foreign', $t2);
    $conn->prepare("INSERT INTO knowledge_user_groups (name, is_active) VALUES (?, 1)")->execute(["$tag Board"]);
    $board = $made['groups'][] = (int)$conn->lastInsertId();
    $gm = $conn->prepare("INSERT INTO knowledge_user_group_members (group_id, member_type, member_id) VALUES (?, 'user', ?)");
    $gm->execute([$board, $board1]); $gm->execute([$board, $board2]);
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $svc = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Finance app", 'tenant_id' => $tenant,
        'owner_user_id' => $owner, 'deputy_user_id' => $deputy, 'groups' => [['method' => 'manual', 'label' => 'FIN', 'manual_team_id' => $team]]]);

    // ---- the list on the service ----
    ok('a person from another company cannot be an access approver',
        str_contains(refusedMsg(fn() => AccessServicesService::save($conn, $actor, ['id' => $svc, 'approvers' => [['type' => 'user', 'id' => $foreign]]])), 'another company'));
    AccessServicesService::save($conn, $actor, ['id' => $svc, 'approvers' => [['type' => 'user', 'id' => $cfo], ['type' => 'group', 'id' => $board], ['type' => 'user', 'id' => $cfo]]]);
    $a = AccessServicesService::approversOf($conn, $svc);
    ok('the service keeps its approvers - a person and a people group, once each', array_column($a['users'], 'id') === [$cfo] && array_column($a['groups'], 'id') === [$board], $a);
    $all = AccessServicesService::approverPeople($conn, $svc);
    sort($all);
    $want = [$cfo, $board1, $board2]; sort($want);
    ok('who may approve now: the person and everyone in the group', $all === $want, $all);

    // ---- the step ----
    $sub = ['id' => 0, 'approval_status' => 'pending', 'approver_kind' => 'svc_approvers', 'access_service_id' => $svc, 'submitted_by_user_id' => $head];
    $who = catalogueStepPeople($conn, $sub);
    ok("The access service's approvers: any of them decides", in_array($cfo, $who['decide'], true) && in_array($board1, $who['decide'], true) && !in_array($owner, $who['decide'], true), $who['decide']);
    $who = catalogueStepPeople($conn, ['submitted_by_user_id' => $board1, 'access_recipient_user_id' => $board2] + $sub);
    ok('never the requester, never the person it is for', !in_array($board1, $who['decide'], true) && !in_array($board2, $who['decide'], true) && in_array($cfo, $who['decide'], true));
    AccessServicesService::save($conn, $actor, ['id' => $svc, 'approvers' => [['type' => 'user', 'id' => $cfo]]]);
    $who = catalogueStepPeople($conn, ['submitted_by_user_id' => $cfo] + $sub);
    ok("with no approver who can, the service's deputy covers (never approved by itself)", $who['decide'] === [$deputy] && $who['deputy_decides'], $who);
    $conn->prepare('UPDATE access_services SET deputy_user_id = NULL WHERE id = ?')->execute([$svc]);
    $who = catalogueStepPeople($conn, ['submitted_by_user_id' => $cfo] + $sub);
    ok('...and with no deputy either, nobody - the fallback, else Stuck', $who['decide'] === [] && $who['reason'] === 'no_approver');
    $conn->prepare('UPDATE access_services SET deputy_user_id = ? WHERE id = ?')->execute([$deputy, $svc]);
    AccessServicesService::save($conn, $actor, ['id' => $svc, 'approvers' => [['type' => 'user', 'id' => $cfo], ['type' => 'group', 'id' => $board]]]);
    ok('a step can be the access approvers', (catalogueNormaliseSteps($conn, [['name' => 'Board', 'who' => 'svc_approvers']])[0]['who'] ?? '') === 'svc_approvers'
        && catalogueStepColumns(['who' => 'svc_approvers'])['approver_kind'] === 'svc_approvers');

    // ---- end to end ----
    echo "\n- end to end\n";
    $noTicket = json_encode(['submitted' => [], 'approved' => [], 'rejected' => []]);
    $conn->prepare("INSERT INTO forms (title, is_active, is_portal_visible, requires_approval, approval_steps, access_service_id, submission_actions) VALUES (?, 1, 1, 1, ?, ?, ?)")
         ->execute(["$tag item", json_encode([['name' => 'Board', 'who' => 'svc_approvers']]), $svc, $noTicket]);
    $item = $made['forms'][] = (int)$conn->lastInsertId();
    $s1 = $made['subs'][] = FormsService::submitForm($conn, $actor, $item, [], $staff);
    ok('the request waits on the access approvers', $conn->query("SELECT approver_kind FROM form_submissions WHERE id = $s1")->fetchColumn() === 'svc_approvers');
    ok('an approver gets the portal Approvals tab, and sees it there', catalogueUserIsApprover($conn, $board2) && in_array($s1, array_column(catalogueUserApprovalsList($conn, $board2)['items'], 'id'), true));
    $card = array_values(array_filter(catalogueUserApprovalsList($conn, $board2)['items'], fn($i) => $i['id'] === $s1))[0] ?? [];
    ok('...as an access approver of the service', ($card['as'] ?? '') === 'approver' && ($card['step_service'] ?? '') === "$tag Finance app", $card['as'] ?? null);
    ok('...and nothing of the owner: no Services I own', !AccessPortal::owns($conn, $board2, $svc) && AccessPortal::ownedServiceIds($conn, $board2) === []);
    catalogueDecideAsPerson($conn, $board2, $s1, 'approved', '');
    $g = $conn->query("SELECT * FROM access_grants WHERE service_id = $svc AND user_id = $staff AND state <> 'removed'")->fetch(PDO::FETCH_ASSOC);
    ok('one approver approving gives the access', $g && (int)$g['submission_id'] === $s1, $g);

    // ---- Changes need an approved request ----
    echo "\n- changes need an approved request\n";
    AccessServicesService::save($conn, $actor, ['id' => $svc, 'changes_need_request' => 1]);
    ok('saved on the service', AccessServicesService::needsRequest($conn, $svc) && AccessServicesService::load($conn, $actor, $svc)['changes_need_request'] === true);
    $r = AccessPortal::ownerChange($conn, $owner, $svc, 'add', $head, 0, 'new in finance');
    ok("the owner's Add waits for an approver", !empty($r['pending']) && !$conn->query("SELECT 1 FROM access_grants WHERE service_id = $svc AND user_id = $head AND state <> 'removed'")->fetchColumn());
    $req = (int)$conn->query("SELECT id FROM access_requests WHERE service_id = $svc AND user_id = $head AND state = 'pending' AND waits_for = 'approvers'")->fetchColumn();
    ok('...an access approver sees it on My access', in_array($req, array_column(AccessPortal::myAccess($conn, $cfo)['approvals'], 'id'), true) && AccessPortal::hasMyAccess($conn, $cfo));
    ok('...the owner cannot decide it', refusedMsg(fn() => AccessPortal::decide($conn, $owner, $req, true, '')) !== '');
    AccessPortal::decide($conn, $cfo, $req, true, 'ok');
    ok('...an approver approves it and the access is given', (bool)$conn->query("SELECT 1 FROM access_grants WHERE service_id = $svc AND user_id = $head AND state <> 'removed'")->fetchColumn());

    if ($url === '') { echo "  SKIP  HTTP checks (set FREEITSM_TEST_URL)\n"; }
    else {
        $api = function (int $who, bool $isAdmin, array $post) use ($url, $sessDir, &$made) {
            $sid = 'zz574' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
            file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:' . ($isAdmin ? 1 : 0) . ';csrf_token|s:64:"' . $csrf . '";');
            $made['sessions'][] = "$sessDir/sess_$sid";
            $ch = curl_init("$url/api/forms/access_services.php");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
            return json_decode((string)curl_exec($ch), true) ?: [];
        };
        // A non-administrator who manages access services, without the Access umbrella.
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', ?, ?, 1, 0)")->execute(["{$tag}desk", "$tag desk", "$tag.desk@example.invalid"]);
        $desk = $made['analysts'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'access')")->execute([$desk]);
        $conn->prepare("INSERT INTO rbac_roles (name, is_active) VALUES (?, 1)")->execute(["$tag desk"]);
        $role = $made['roles'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO rbac_role_capabilities (role_id, capability_key) VALUES (?, 'access.services')")->execute([$role]);
        $conn->prepare("INSERT INTO rbac_analyst_roles (analyst_id, role_id) VALUES (?, ?)")->execute([$desk, $role]);

        $r = $api($desk, false, ['action' => 'grant', 'service_id' => $svc, 'user_id' => $board1]);
        ok("the service desk's direct add is refused", empty($r['success']) && ($r['code'] ?? '') === 'needs_request', $r);
        $r = $api($desk, false, ['action' => 'grant', 'service_id' => $svc, 'user_id' => $board1, 'emergency' => 1, 'reason' => 'x']);
        ok('an emergency add needs the Access umbrella', empty($r['success']) && ($r['code'] ?? '') === 'forbidden', $r);
        $r = $api($admin, true, ['action' => 'grant', 'service_id' => $svc, 'user_id' => $board1, 'emergency' => 1]);
        ok('...and a reason', empty($r['success']), $r);
        $r = $api($admin, true, ['action' => 'grant', 'service_id' => $svc, 'user_id' => $board1, 'emergency' => 1, 'reason' => 'month-end close tonight']);
        ok('a full Access administrator can make an emergency add', !empty($r['success']) && !empty($r['emergency']), $r);
        $aud = $conn->query("SELECT new_value FROM access_audit WHERE service_id = $svc AND field_name = 'emergency_add'")->fetchColumn();
        ok('...it is on the audit trail, with the reason', is_string($aud) && str_contains($aud, 'month-end close tonight'), $aud);
        $bell = (int)$conn->query("SELECT COALESCE(SUM(event_count), 0) FROM portal_notifications WHERE user_id = $owner AND event_type = 'access.emergency_add'")->fetchColumn();
        ok('...and the owner is told on their portal bell at once', $bell === 1, $bell);
    }
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($mailbox !== false) catalogueApprovalSettingSave($conn, 'forms_approval_mailbox_id', (string)$mailbox);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $tasks = $in($conn->query("SELECT task_id FROM access_changes WHERE service_id IN ($svcs) AND task_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
    $conn->exec("DELETE FROM portal_notifications WHERE event_type IN ('access.emergency_add', 'access.given') AND user_id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM access_requests WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_approvers WHERE service_id IN ($svcs)");
    try { $conn->exec("DELETE FROM access_audit WHERE service_id IN ($svcs)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'access_service' AND entity_id IN ($svcs)");
    $conn->exec("UPDATE forms SET access_service_id = NULL WHERE id IN (" . $in($made['forms']) . ")");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    foreach (['task_history', 'task_comments'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE task_id IN ($tasks)"); } catch (Throwable $e) {} }
    try { $conn->exec("DELETE FROM notifications WHERE entity_type = 'task' AND entity_id IN ($tasks)"); } catch (Throwable $e) {}
    try { $conn->exec("DELETE FROM calendar_events WHERE task_id IN ($tasks)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM tasks WHERE id IN ($tasks)");
    $subs = $in($made['subs']);
    foreach (['form_submission_data', 'form_submission_approval_events', 'form_submission_votes'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE submission_id IN ($subs)"); } catch (Throwable $e) {} }
    try { $conn->exec("DELETE FROM portal_notifications WHERE entity_type = 'catalogue_request' AND entity_id IN ($subs)"); $conn->exec("DELETE FROM notifications WHERE entity_type = 'catalogue_request' AND entity_id IN ($subs)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM form_submissions WHERE id IN ($subs)");
    $conn->exec("DELETE FROM forms WHERE id IN (" . $in($made['forms']) . ")");
    $conn->exec("DELETE FROM knowledge_user_group_members WHERE group_id IN (" . $in($made['groups']) . ")");
    $conn->exec("DELETE FROM knowledge_user_groups WHERE id IN (" . $in($made['groups']) . ")");
    $conn->exec("DELETE FROM teams WHERE id IN (" . $in($made['teams']) . ")");
    $conn->exec("DELETE FROM rbac_analyst_roles WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM rbac_role_capabilities WHERE role_id IN (" . $in($made['roles']) . ")");
    $conn->exec("DELETE FROM rbac_roles WHERE id IN (" . $in($made['roles']) . ")");
    $conn->exec("DELETE FROM analyst_modules WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM analysts WHERE id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM tenants WHERE id IN (" . $in($made['tenants']) . ")");
    foreach ($made['sessions'] as $f) @unlink($f);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE '$tag%') + (SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM forms WHERE title LIKE '$tag%')")->fetchColumn();
    ok('everything it made is gone again', $left === 0, $left);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
