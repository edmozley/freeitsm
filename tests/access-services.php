<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #505: access services (includes/services/access_services.php).
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/access-services.php
 *
 * Makes ZZ people, a ZZ team, a ZZ Entra connection with ZZ groups, and ZZ access
 * services, then deletes them all again. Nothing talks to Microsoft: the Entra
 * changes tested here are the ones FreeITSM refuses before any call (writes off, a
 * synced group, a person never imported) - each must be a FAILED change with the
 * reason, never silence.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/access_services.php';
require_once __DIR__ . '/../includes/services/tasks.php';
require_once __DIR__ . '/../includes/services/forms.php';
require_once __DIR__ . '/../includes/catalogue_approvals.php';
require_once __DIR__ . '/../includes/catalogue_approval_people.php';
require_once __DIR__ . '/../includes/access_entra.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}
/** Runs $fn and returns the ServiceError message it threw, or '' when it did not throw. */
function refused(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->getMessage(); }
}

$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
echo "Access services (GH #505)\n";
if (!AccessServicesService::formsReady($conn) || !accessEntraWriteColumnsReady($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$tag = 'ZZ505' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$analyst = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($analyst, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'providers' => [], 'services' => [], 'tasks' => [], 'forms' => [], 'subs' => []];

$person = function (string $n) use ($conn, $tag, $tenant, &$made) {
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")
         ->execute(["$tag.$n@example.invalid", "$tag $n", $tenant]);
    return $made['users'][] = (int)$conn->lastInsertId();
};

try {
    $ana = $person('ana'); $ben = $person('ben'); $cat = $person('cat'); $owner = $person('owner'); $deputy = $person('deputy');
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, graph_write_enabled)
                    VALUES (?, 'oidc', 'https://login.microsoftonline.com/11111111-1111-1111-1111-111111111111/v2.0', ?, 0)")
         ->execute(["$tag Entra", '22222222-2222-2222-2222-222222222222']);
    $prov = $made['providers'][] = (int)$conn->lastInsertId();
    $grp = function (string $n, int $synced) use ($conn, $prov, $tag) {
        $conn->prepare("INSERT INTO directory_groups (provider_id, external_id, display_name, member_count, is_active, on_prem_synced, role_assignable)
                        VALUES (?, ?, ?, 0, 1, ?, 0)")
             ->execute([$prov, strtolower(sprintf('%08x-0000-0000-0000-%012d', crc32($n), random_int(1, 999999))), "$tag $n", $synced]);
        return (int)$conn->lastInsertId();
    };
    $gCloud = $grp('SG-Cloud', 0);
    $gSynced = $grp('SG-Synced', 1);

    // ---- the service ----
    echo "\n- saving a service\n";
    ok('a name is required', str_contains(refused(fn() => AccessServicesService::save($conn, $actor, ['name' => '', 'groups' => []])), 'name'));
    ok('a group is required', str_contains(refused(fn() => AccessServicesService::save($conn, $actor, ['name' => "$tag x", 'groups' => []])), 'group'));
    ok('by hand needs a team', str_contains(refused(fn() => AccessServicesService::save($conn, $actor, ['name' => "$tag x",
        'groups' => [['method' => 'manual', 'label' => 'the share']]])), 'team'));
    ok('the deputy is not the owner', str_contains(refused(fn() => AccessServicesService::save($conn, $actor, ['name' => "$tag x",
        'owner_user_id' => $owner, 'deputy_user_id' => $owner, 'groups' => [['method' => 'manual', 'label' => 'x', 'manual_team_id' => $team]]])), 'deputy'));

    $manual = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Finance share", 'tenant_id' => $tenant,
        'owner_user_id' => $owner, 'deputy_user_id' => $deputy,
        'groups' => [['method' => 'manual', 'label' => 'FINANCE on FS01', 'manual_team_id' => $team]]]);
    $s = AccessServicesService::load($conn, $actor, $manual);
    ok('saved with its owner, deputy and by-hand group', $s['owner']['id'] === $owner && $s['deputy']['id'] === $deputy
        && count($s['groups']) === 1 && $s['groups'][0]['method'] === 'manual' && $s['groups'][0]['display'] === 'FINANCE on FS01', $s);
    ok('defaults: removal by the owner, owner changes straight away', $s['removal_mode'] === 'owner' && $s['owner_change_mode'] === 'immediate' && !$s['needs_owner']);
    ok('a second service with the same name is refused', str_contains(refused(fn() => AccessServicesService::save($conn, $actor, ['name' => "$tag finance SHARE",
        'groups' => [['method' => 'manual', 'label' => 'x', 'manual_team_id' => $team]]])), 'already'));

    // ---- by hand: grant -> task -> done ----
    echo "\n- by hand\n";
    $r = AccessServicesService::grant($conn, $manual, $ana, ['source' => 'analyst', 'by_analyst_id' => $analyst]);
    $ch = $conn->query("SELECT * FROM access_changes WHERE grant_id = {$r['grant_id']} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $made['tasks'][] = (int)$ch['task_id'];
    $task = $conn->query("SELECT * FROM tasks WHERE id = " . (int)$ch['task_id'])->fetch(PDO::FETCH_ASSOC);
    ok('the add waits on a task for the team', $r['state'] === 'adding' && $ch['state'] === 'waiting' && $task && (int)$task['assigned_team_id'] === $team, [$r, $ch['state']]);
    ok('the task says who and what', $task && str_contains($task['title'], "$tag ana") && str_contains($task['title'], 'FINANCE on FS01'), $task['title'] ?? '');
    $again = AccessServicesService::grant($conn, $manual, $ana, ['source' => 'analyst']);
    ok('asking again while it is on its way adds nothing', !empty($again['already']) && $again['grant_id'] === $r['grant_id']);

    $doneId = TasksService::completeStatusId($conn);
    TasksService::moveTask($conn, $actor, (int)$ch['task_id'], ['status_id' => $doneId]);
    $g = $conn->query("SELECT * FROM access_grants WHERE id = {$r['grant_id']}")->fetch(PDO::FETCH_ASSOC);
    ok('ticking the task Done finishes the change and gives the access', $g['state'] === 'active' && $g['granted_datetime'] !== null, $g['state']);

    // ---- removal: a reason; a cancelled task is a FAILED change ----
    echo "\n- removing\n";
    ok('a removal needs a reason', str_contains(refused(fn() => AccessServicesService::remove($conn, $r['grant_id'], ['reason' => ''])), 'why'));
    $rm = AccessServicesService::remove($conn, $r['grant_id'], ['source' => 'analyst', 'reason' => 'moved team', 'by_analyst_id' => $analyst]);
    $ch2 = $conn->query("SELECT * FROM access_changes WHERE grant_id = {$r['grant_id']} AND action = 'remove' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $made['tasks'][] = (int)$ch2['task_id'];
    ok('the removal waits on a "Remove ... from" task', $rm['state'] === 'removing' && str_starts_with((string)$conn->query('SELECT title FROM tasks WHERE id = ' . (int)$ch2['task_id'])->fetchColumn(), 'Remove'));
    $otherClosed = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 1 AND is_active = 1 AND id <> " . (int)$doneId . " ORDER BY display_order LIMIT 1")->fetchColumn();
    $bellBefore = (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE entity_type = 'access_service' AND entity_id = $manual")->fetchColumn();
    if ($otherClosed) {
        TasksService::moveTask($conn, $actor, (int)$ch2['task_id'], ['status_id' => $otherClosed]);
        $ch2b = $conn->query("SELECT * FROM access_changes WHERE id = {$ch2['id']}")->fetch(PDO::FETCH_ASSOC);
        $g = $conn->query("SELECT state FROM access_grants WHERE id = {$r['grant_id']}")->fetchColumn();
        ok('closing the task any other way (Cancelled) fails the change - never left waiting', $ch2b['state'] === 'failed' && $g === 'failed', [$ch2b['state'], $g]);
        $bellAfter = (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE entity_type = 'access_service' AND entity_id = $manual")->fetchColumn();
        ok('a failed change rings the bell', $bellAfter > $bellBefore || (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE entity_type = 'access_service' AND entity_id = $manual AND read_datetime IS NULL")->fetchColumn() > 0);
        // Try again makes a new task; Mark done records it with who said so.
        $st = AccessServicesService::retry($conn, $actor, (int)$ch2['id']);
        $retryTask = (int)$conn->query("SELECT task_id FROM access_changes WHERE id = {$ch2['id']}")->fetchColumn();
        $made['tasks'][] = $retryTask;
        ok('Try again starts it again (a new task)', $st === 'waiting' && $retryTask !== (int)$ch2['task_id']);
        AccessServicesService::markDone($conn, $actor, (int)$ch2['id'], 'done on the file server');
        $ch2c = $conn->query("SELECT * FROM access_changes WHERE id = {$ch2['id']}")->fetch(PDO::FETCH_ASSOC);
        $g = $conn->query("SELECT * FROM access_grants WHERE id = {$r['grant_id']}")->fetch(PDO::FETCH_ASSOC);
        ok('Mark done records who said so, and the access ends', $ch2c['state'] === 'done' && str_contains($ch2c['message'], 'ZZ tester') && $g['state'] === 'removed'
            && $g['removed_reason'] === 'moved team' && $g['removal_source'] === 'analyst', [$ch2c['message'], $g['state']]);
    } else {
        ok('a second closed task status exists to test Cancelled', false, 'no other closed status');
    }
    ok('the removed spell stays as history', (int)$conn->query("SELECT COUNT(*) FROM access_grants WHERE service_id = $manual AND user_id = $ana")->fetchColumn() === 1);
    ok('a service with history cannot be deleted', str_contains(refused(fn() => AccessServicesService::delete($conn, $actor, $manual)), 'history'));

    // ---- Entra: refused before any call, each a failed change with the reason ----
    echo "\n- Entra (no network)\n";
    ok('editing a service keeps its id', AccessServicesService::save($conn, $actor, ['id' => $manual, 'groups' => [['method' => 'manual', 'label' => 'FINANCE on FS01', 'manual_team_id' => $team]]]) === $manual);
    $entra = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag SAP", 'tenant_id' => $tenant, 'owner_user_id' => $owner,
        'groups' => [['method' => 'entra', 'directory_group_id' => $gCloud]]]);
    $r2 = AccessServicesService::grant($conn, $entra, $ben, ['source' => 'analyst', 'by_analyst_id' => $analyst]);
    $c = $conn->query("SELECT * FROM access_changes WHERE grant_id = {$r2['grant_id']} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('a person never imported from the connection: failed, and says why', !$r2['ok'] && $c['state'] === 'failed' && str_contains($c['message'], 'not been imported'), $c['message']);
    $conn->prepare("INSERT INTO user_sso_identities (user_id, provider_id, subject, source_ref) VALUES (?, ?, ?, ?)")
         ->execute([$ben, $prov, 'entra:33333333-3333-3333-3333-333333333333', '33333333-3333-3333-3333-333333333333']);
    AccessServicesService::retry($conn, $actor, (int)$c['id']);
    $c = $conn->query("SELECT * FROM access_changes WHERE id = {$c['id']}")->fetch(PDO::FETCH_ASSOC);
    ok('writes switched off on the connection: failed, and says where to turn them on', $c['state'] === 'failed' && str_contains($c['message'], 'switched off'), $c['message']);
    ok('Try again counted the attempts', (int)$c['attempts'] === 2);
    $synced = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Synced", 'tenant_id' => $tenant,
        'groups' => [['method' => 'entra', 'directory_group_id' => $gSynced]]]);
    $r3 = AccessServicesService::grant($conn, $synced, $ben, ['source' => 'analyst']);
    $c3 = $conn->query("SELECT message FROM access_changes WHERE grant_id = {$r3['grant_id']}")->fetchColumn();
    ok('a group synced from on-premises AD is refused before any call', !$r3['ok'] && str_contains($c3, 'on-premises'), $c3);
    $svcList = AccessServicesService::listServices($conn, $actor, $tenant);
    $sap = array_values(array_filter($svcList, fn($x) => $x['id'] === $entra))[0] ?? [];
    ok('the list counts the failures', ($sap['failed_count'] ?? 0) >= 1 && $sap['groups'][0]['writes_on'] === false, $sap['failed_count'] ?? null);
    [$n] = AccessServicesService::failedRecently($conn);
    ok('Watchtower counts failed changes in the last 24h', $n >= 2, $n);
    AccessServicesService::cancelChange($conn, $actor, (int)$c['id']);
    ok('cancelling the only add ends the spell as removed', $conn->query("SELECT state FROM access_grants WHERE id = {$r2['grant_id']}")->fetchColumn() === 'removed');

    // ---- after an import: found / removed in the directory ----
    echo "\n- comparing with the directory\n";
    $follow = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Follow", 'tenant_id' => $tenant,
        'groups' => [['method' => 'manual', 'directory_group_id' => $gCloud, 'manual_team_id' => $team]]]);
    $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_datetime) VALUES (?, ?, 'active', 'analyst', UTC_TIMESTAMP())")->execute([$follow, $ana]);
    $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?), (?, ?)")->execute([$gCloud, $cat, $gCloud, $ben]);
    $rc = AccessServicesService::reconcileProvider($conn, $prov);
    $found = $conn->query("SELECT user_id FROM access_grants WHERE service_id = $follow AND source = 'directory' AND state = 'active' ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN);
    ok('people in the group FreeITSM did not add are "found in the directory"', array_map('intval', $found) === [$ben, $cat], $found);
    $anaRow = $conn->query("SELECT state, removal_source FROM access_grants WHERE service_id = $follow AND user_id = $ana")->fetch(PDO::FETCH_ASSOC);
    ok('a record whose person left the group is "removed in the directory"', $anaRow['state'] === 'removed' && $anaRow['removal_source'] === 'directory', $anaRow);
    ok('the counts come back for the run message', $rc['found'] >= 2 && $rc['gone'] >= 1, $rc);
    $rc2 = AccessServicesService::reconcileProvider($conn, $prov);
    ok('a second comparison changes nothing', $rc2 === ['found' => 0, 'gone' => 0], $rc2);

    // ---- catalogue: the item, a new version, the owner step, approval ----
    echo "\n- catalogue requests\n";
    $conn->prepare("INSERT INTO forms (title, is_active, requires_approval, access_service_id) VALUES (?, 1, 1, ?)")->execute(["$tag item", $manual]);
    $form = $made['forms'][] = (int)$conn->lastInsertId();
    ok('the item gives the service', AccessServicesService::forForm($conn, $form) === $manual);
    $conn->prepare("INSERT INTO forms (title, is_active, parent_form_id) VALUES (?, 1, ?)")->execute(["$tag item v2", $form]);
    $v2 = $made['forms'][] = (int)$conn->lastInsertId();
    AccessServicesService::copyForForm($conn, $conn->query("SELECT * FROM forms WHERE id = $form")->fetch(PDO::FETCH_ASSOC), $v2);
    ok('a new version keeps it (createVersion TRAP)', AccessServicesService::forForm($conn, $v2) === $manual);
    ok('the forms editor saves only when the key is sent', (function () use ($conn, $v2, $manual) {
        AccessServicesService::saveForForm($conn, $v2, ['title' => 'x']);
        return AccessServicesService::forForm($conn, $v2) === $manual;
    })());
    $svc = AccessServicesService::load($conn, $actor, $manual);
    ok('the list names the item that gives it', in_array($v2, array_column($svc['forms'], 'id'), true) && !in_array($form, array_column($svc['forms'], 'id'), true), $svc['forms']);

    $sub = ['id' => 0, 'approval_status' => 'pending', 'approver_kind' => 'svc_owner', 'access_service_id' => $manual, 'submitted_by_user_id' => $cat];
    $who = catalogueStepPeople($conn, $sub);
    ok('"The access service\'s owner" step: the owner decides, and the deputy as an equal (default)', in_array($owner, $who['decide'], true)
        && ($who['service']['id'] ?? 0) === $manual, $who);
    $who2 = catalogueStepPeople($conn, ['submitted_by_user_id' => $owner] + $sub);
    ok('the owner never decides their own request - the deputy does', !in_array($owner, $who2['decide'], true) && in_array($deputy, $who2['decide'], true), $who2['decide']);
    ok('no service on the request: nobody, so the step goes to its fallback', catalogueStepPeople($conn, ['access_service_id' => 0] + $sub)['reason'] === 'no_service');

    $conn->prepare("INSERT INTO form_submissions (form_id, submitted_by_user_id, approval_status, access_service_id) VALUES (?, ?, 'approved', ?)")->execute([$v2, $cat, $manual]);
    $subId = $made['subs'][] = (int)$conn->lastInsertId();
    AccessServicesService::afterApproval($conn, $conn->query("SELECT * FROM form_submissions WHERE id = $subId")->fetch(PDO::FETCH_ASSOC));
    $g = $conn->query("SELECT * FROM access_grants WHERE service_id = $manual AND user_id = $cat ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t = (int)$conn->query("SELECT task_id FROM access_changes WHERE grant_id = " . (int)($g['id'] ?? 0))->fetchColumn();
    $made['tasks'][] = $t;
    ok('approving the request gives the requester the service, with the request on record', $g && $g['source'] === 'request' && (int)$g['submission_id'] === $subId && $g['state'] === 'adding', $g);

    // ---- end to end, through FormsService::submitForm and the portal decision ----
    echo "
- end to end
";
    $steps = json_encode([['name' => 'Service owner', 'who' => 'svc_owner']]);
    // An empty "when approved" list = deliberately nothing, so no ticket is raised (and none to clean up).
    $noTicket = json_encode(['submitted' => [], 'approved' => [], 'rejected' => []]);
    $conn->prepare("INSERT INTO forms (title, is_active, is_portal_visible, requires_approval, approval_steps, access_service_id, submission_actions) VALUES (?, 1, 1, 1, ?, ?, ?)")
         ->execute(["$tag e2e", $steps, $manual, $noTicket]);
    $e2e = $made['forms'][] = (int)$conn->lastInsertId();
    $subE = $made['subs'][] = FormsService::submitForm($conn, $actor, $e2e, [], $ben);
    $row = $conn->query("SELECT * FROM form_submissions WHERE id = $subE")->fetch(PDO::FETCH_ASSOC);
    ok('a portal request snapshots the service and waits on its owner', $row['approval_status'] === 'pending' && $row['approver_kind'] === 'svc_owner'
        && (int)$row['access_service_id'] === $manual, [$row['approval_status'], $row['approver_kind'], $row['access_service_id']]);
    ok('the owner of an access service gets the portal Approvals tab', catalogueUserIsApprover($conn, $owner) && catalogueUserIsApprover($conn, $deputy));
    ok('the owner sees it on the portal Approvals page', in_array($subE, array_column(catalogueUserApprovalsList($conn, $owner)['items'], 'id'), true));
    ok('...and it says why: as the owner of the service', (array_values(array_filter(catalogueUserApprovalsList($conn, $owner)['items'], fn($i) => $i['id'] === $subE))[0]['step_service'] ?? '') === "$tag Finance share");
    catalogueDecideAsPerson($conn, $owner, $subE, 'approved', '');
    $g = $conn->query("SELECT * FROM access_grants WHERE service_id = $manual AND user_id = $ben AND state <> 'removed'")->fetch(PDO::FETCH_ASSOC);
    $made['tasks'][] = (int)$conn->query("SELECT task_id FROM access_changes WHERE grant_id = " . (int)($g['id'] ?? 0))->fetchColumn();
    ok('the owner approving gives the requester the access', $g && (int)$g['submission_id'] === $subE && $g['source'] === 'request', $g);

    $conn->prepare("INSERT INTO forms (title, is_active, is_portal_visible, requires_approval, access_service_id, submission_actions) VALUES (?, 1, 1, 0, ?, ?)")->execute(["$tag free", $manual, $noTicket]);
    $free = $made['forms'][] = (int)$conn->lastInsertId();
    $subF = $made['subs'][] = FormsService::submitForm($conn, $actor, $free, [], $ana);
    $g = $conn->query("SELECT * FROM access_grants WHERE service_id = $manual AND user_id = $ana AND state <> 'removed'")->fetch(PDO::FETCH_ASSOC);
    ok('an item with no approval gives nothing - access only ever follows an approval', !$g, $g);

    $conn->prepare("INSERT INTO forms (title, is_active, is_portal_visible, requires_approval, access_service_id, submission_actions) VALUES (?, 1, 1, 1, ?, ?)")->execute(["$tag nobody", $manual, $noTicket]);
    $nobody = $made['forms'][] = (int)$conn->lastInsertId();
    $before = (int)$conn->query("SELECT COUNT(*) FROM access_grants WHERE service_id = $manual")->fetchColumn();
    $subN = $made['subs'][] = FormsService::submitForm($conn, $actor, $nobody, [], $deputy);
    ok('an item that needs approval but has no approver never hands out access unchecked',
        (int)$conn->query("SELECT COUNT(*) FROM access_grants WHERE service_id = $manual")->fetchColumn() === $before);

    // ---- the service's own choice: Give it without approval ----
    AccessServicesService::save($conn, $actor, ['id' => $manual, 'grant_without_approval' => 1]);
    ok('Give it without approval is saved on the service', AccessServicesService::load($conn, $actor, $manual)['grant_without_approval'] === true);
    $subF2 = $made['subs'][] = FormsService::submitForm($conn, $actor, $free, [], $deputy);
    $g = $conn->query("SELECT * FROM access_grants WHERE service_id = $manual AND user_id = $deputy AND state <> 'removed'")->fetch(PDO::FETCH_ASSOC);
    $made['tasks'][] = (int)$conn->query("SELECT task_id FROM access_changes WHERE grant_id = " . (int)($g['id'] ?? 0))->fetchColumn();
    ok('...then an item with no approval gives it as soon as it is asked for', $g && (int)$g['submission_id'] === $subF2 && $g['source'] === 'request', $g);
    $before = (int)$conn->query("SELECT COUNT(*) FROM access_grants WHERE service_id = $manual")->fetchColumn();
    $made['subs'][] = FormsService::submitForm($conn, $actor, $nobody, [], $owner);
    ok('...but an item that needs approval with nobody to give it still gives nothing',
        (int)$conn->query("SELECT COUNT(*) FROM access_grants WHERE service_id = $manual")->fetchColumn() === $before);
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    // ---- clean up every ZZ row ----
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'access_service' AND entity_id IN ($svcs)");
    $conn->exec("UPDATE forms SET access_service_id = NULL WHERE id IN (" . $in($made['forms']) . ")");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    $tasks = $in(array_filter($made['tasks']));
    foreach (['task_history', 'task_comments', 'notifications'] as $tbl) {
        try { $conn->exec($tbl === 'notifications' ? "DELETE FROM notifications WHERE entity_type = 'task' AND entity_id IN ($tasks)" : "DELETE FROM $tbl WHERE task_id IN ($tasks)"); } catch (Throwable $e) {}
    }
    try { $conn->exec("DELETE FROM calendar_events WHERE task_id IN ($tasks)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM tasks WHERE id IN ($tasks)");
    $subs = $in($made['subs']);
    foreach (['form_submission_data', 'form_submission_approval_events', 'form_submission_votes'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE submission_id IN ($subs)"); } catch (Throwable $e) {} }
    try { $conn->exec("DELETE FROM portal_notifications WHERE entity_type = 'catalogue_request' AND entity_id IN ($subs)"); $conn->exec("DELETE FROM notifications WHERE entity_type = 'catalogue_request' AND entity_id IN ($subs)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM form_submissions WHERE id IN ($subs)");
    $conn->exec("DELETE FROM forms WHERE id IN (" . $in(array_reverse($made['forms'])) . ") ORDER BY id DESC");
    $prov = $in($made['providers']);
    $conn->exec("DELETE FROM directory_group_members WHERE group_id IN (SELECT id FROM directory_groups WHERE provider_id IN ($prov))");
    $conn->exec("DELETE FROM directory_groups WHERE provider_id IN ($prov)");
    $conn->exec("DELETE FROM user_sso_identities WHERE provider_id IN ($prov)");
    $conn->exec("DELETE FROM auth_providers WHERE id IN ($prov)");
    $conn->exec("DELETE FROM teams WHERE id IN (" . $in($made['teams']) . ")");
    // Belt and braces: a ticket raised for a ZZ person (and what hangs off it) goes before the person.
    $zzTickets = $conn->query("SELECT id FROM tickets WHERE user_id IN (" . $in($made['users']) . ")")->fetchAll(PDO::FETCH_COLUMN);
    if ($zzTickets) {
        $tl = $in($zzTickets);
        foreach ($conn->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tickets'")->fetchAll(PDO::FETCH_NUM) as [$tbl, $col]) {
            $conn->exec("DELETE FROM `$tbl` WHERE `$col` IN ($tl)");
        }
        try { $conn->exec("DELETE FROM ticket_audit WHERE ticket_id IN ($tl)"); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM tickets WHERE id IN ($tl)");
    }
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE '$tag%') + (SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM tasks WHERE title LIKE '%$tag%')")->fetchColumn();
    ok('cleaned up', $left === 0, $left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
