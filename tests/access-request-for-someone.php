<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. Writes ZZ572 people, groups, a team, an
   access service, forms and requests, and removes them in its finally block. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Access requested for someone else (GH #572) and the People question it needs on the
 * portal (discussion #330's three rules).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/access-request-for-someone.php
 *
 * Discussion #330 - a People question on the portal:
 *   - not offered unless ticked AND the asker is in one of its people groups;
 *   - searched by name only (an email finds nobody), own company only, never anybody
 *     hidden ("Never appear in portal lookups") or inactive;
 *   - a crafted submit naming a hidden person is refused; the search endpoint agrees.
 * GH #572 - the item's "To":
 *   - the request snapshots the person chosen; approval gives THEM the access, not the requester;
 *   - somebody who has left, or from another company, is refused when the request is SENT;
 *   - left empty, the requester gets it (decision 3);
 *   - neither requester nor recipient decides a step (an owner who is the recipient: the deputy);
 *   - "the recipient's manager" step: their manager decides; when that manager is the
 *     requester, nobody can (fallback / Stuck - @Dr4inder's note);
 *   - the recipient is told on their portal bell when the access is given, and My access
 *     says "requested for you by".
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
function refusedMsg(callable $fn): string {
    try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage(); }
}

echo "\nAccess requested for someone else (GH #572, discussion #330)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "  SKIPPED - set FREEITSM_TEST_DATABASE to this install's (throwaway) database.\n"; exit(0); }
if (!AccessServicesService::recipientReady($conn) || !FormsService::portalPeopleReady($conn) || !cataloguePeopleAvailable($conn)) {
    echo "  SKIPPED - run Database Verification first.\n"; exit(0);
}
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');

$tag = 'ZZ572' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => [], 'forms' => [], 'subs' => [], 'groups' => [], 'tenants' => [], 'tasks' => []];
$mailbox = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'forms_approval_mailbox_id'")->fetchColumn();

$person = function (string $n, ?int $t = null) use ($conn, $tag, $tenant, &$made) {
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")
         ->execute(["$tag.$n@example.invalid", "$tag $n", $t ?? $tenant]);
    return $made['users'][] = (int)$conn->lastInsertId();
};

try {
    catalogueApprovalSettingSave($conn, 'forms_approval_mailbox_id', '');   // no email in a test
    // The head of department asks; the member of staff gets it; a board decides.
    $head = $person('head'); $staff = $person('staff'); $other = $person('other'); $hidden = $person('hidden');
    $leaver = $person('leaver'); $owner = $person('owner'); $deputy = $person('deputy'); $boss = $person('boss');
    $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Elsewhere", strtolower($tag) . '-else']);
    $tenant2 = $made['tenants'][] = (int)$conn->lastInsertId();
    $foreign = $person('foreign', $tenant2);
    $conn->prepare("UPDATE users SET portal_lookup_hidden = 1 WHERE id = ?")->execute([$hidden]);
    $conn->prepare("UPDATE users SET is_active = 0 WHERE id = ?")->execute([$leaver]);
    $conn->prepare("UPDATE users SET manager_id = ? WHERE id = ?")->execute([$boss, $staff]);

    $conn->prepare("INSERT INTO knowledge_user_groups (name, is_active) VALUES (?, 1)")->execute(["$tag Heads of department"]);
    $heads = $made['groups'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO knowledge_user_group_members (group_id, member_type, member_id) VALUES (?, 'user', ?)")->execute([$heads, $head]);

    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $svc = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Finance app", 'tenant_id' => $tenant,
        'owner_user_id' => $owner, 'deputy_user_id' => $deputy,
        'groups' => [['method' => 'manual', 'label' => 'FINANCE', 'manual_team_id' => $team]]]);

    // ---- Discussion #330: a People question on the portal ----
    echo "\n- a People question on the portal (discussion #330)\n";
    $field = ['field_type' => 'lookup', 'config' => ['lookup_source' => 'user', 'portal_lookup' => true]];
    ok('ticked but no people group chosen: not offered', !FormsService::lookupPortalAllowed($field, $conn, $head));
    $field['config']['portal_groups'] = [$heads];
    ok('with a group: offered to its members', FormsService::lookupPortalAllowed($field, $conn, $head));
    ok('...and nobody else', !FormsService::lookupPortalAllowed($field, $conn, $staff));
    ok('a caller that passes no connection or person gets no (fails closed)', !FormsService::lookupPortalAllowed($field));
    $names = fn(array $rows) => array_column($rows, 'label');
    $scope = FormsService::lookupPortalScope($conn, $head);
    ok('the portal search finds a colleague by name', in_array("$tag staff", $names(FormsService::lookupSearch($conn, 'user', "$tag staff", $scope, 20, [], true)), true));
    ok('...but not by email (names only)', FormsService::lookupSearch($conn, 'user', "$tag.staff@example", $scope, 20, [], true) === []);
    $all = $names(FormsService::lookupSearch($conn, 'user', $tag, $scope, 50, [], true));
    ok('never somebody marked Never appear in portal lookups', !in_array("$tag hidden", $all, true), $all);
    ok('never somebody who has left', !in_array("$tag leaver", $all, true), $all);
    ok('own company only', !in_array("$tag foreign", $all, true), $all);
    ok('staff still find the hidden person as before', in_array("$tag hidden", $names(FormsService::lookupSearch($conn, 'user', $tag, null, 50)), true));
    ok('the submit check agrees: the hidden person cannot be chosen on the portal', !FormsService::lookupValueAllowed($conn, 'user', $hidden, $scope, [], true)
        && FormsService::lookupValueAllowed($conn, 'user', $staff, $scope, [], true));

    // ---- GH #572: the item ----
    echo "\n- the item gives access to the person chosen (GH #572)\n";
    $noTicket = json_encode(['submitted' => [], 'approved' => [], 'rejected' => []]);
    $mkItem = function (array $steps, string $to = 'Member of staff') use ($conn, $tag, $svc, $noTicket, $heads, &$made) {
        $conn->prepare("INSERT INTO forms (title, is_active, is_portal_visible, requires_approval, approval_steps, access_service_id, access_recipient_question, submission_actions)
                        VALUES (?, 1, 1, 1, ?, ?, ?, ?)")
             ->execute(["$tag item", json_encode($steps), $svc, $to !== '' ? $to : null, $noTicket]);
        $fid = $made['forms'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO form_fields (form_id, field_type, label, config, sort_order) VALUES (?, 'lookup', 'Member of staff', ?, 1)")
             ->execute([$fid, json_encode(['lookup_source' => 'user', 'portal_lookup' => true, 'portal_groups' => [$heads]])]);
        return $fid;
    };
    $ask = function (int $formId, int $by, ?int $for) use ($conn, $actor, &$made) {
        $fieldId = (int)$conn->query("SELECT id FROM form_fields WHERE form_id = $formId")->fetchColumn();
        $data = $for ? [$fieldId => json_encode(['id' => $for, 'label' => 'x'])] : [];
        return $made['subs'][] = FormsService::submitForm($conn, $actor, $formId, $data, $by);
    };
    $row = fn(int $sid) => $conn->query("SELECT * FROM form_submissions WHERE id = $sid")->fetch(PDO::FETCH_ASSOC);
    $grantOf = fn(int $uid) => $conn->query("SELECT * FROM access_grants WHERE service_id = $svc AND user_id = $uid AND state <> 'removed' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    $item = $mkItem([['name' => 'Board', 'who' => 'svc_owner']]);
    ok('the item names its People question', AccessServicesService::recipientQuestionForForm($conn, $item) === 'Member of staff');
    $s1 = $ask($item, $head, $staff);
    $r1 = $row($s1);
    ok('the request keeps who it is for', (int)$r1['access_recipient_user_id'] === $staff && (int)$r1['submitted_by_user_id'] === $head, $r1['access_recipient_user_id']);
    ok('the hidden person cannot be named, even by a crafted post', str_contains(refusedMsg(fn() => $ask($item, $head, $hidden)), 'not something you can choose'));
    ok('somebody from another company is refused when the request is sent', refusedMsg(fn() => $ask($item, $head, $foreign)) !== '');
    $conn->prepare("UPDATE users SET portal_lookup_hidden = 0 WHERE id = ?")->execute([$leaver]);
    ok('somebody who has left is refused when the request is sent', refusedMsg(fn() => $ask($item, $head, $leaver)) !== '');
    catalogueDecideAsPerson($conn, $owner, $s1, 'approved', '');
    $g = $grantOf($staff);
    ok('approval gives the access to the member of staff', $g && (int)$g['submission_id'] === $s1 && $g['source'] === 'request', $g);
    ok('...and not to the head of department who asked', !$grantOf($head));
    if ($g) $made['tasks'][] = (int)$conn->query("SELECT task_id FROM access_changes WHERE grant_id = " . (int)$g['id'])->fetchColumn();

    // The by-hand change is done: the access is active, and the recipient is told.
    $task = (int)end($made['tasks']);
    AccessServicesService::taskStatusChanged($conn, $task, true, false);
    $bell = (int)$conn->query("SELECT COALESCE(SUM(event_count), 0) FROM portal_notifications WHERE user_id = $staff AND event_type = 'access.given'")->fetchColumn();
    ok('once given, the member of staff is told on their portal bell', $bell === 1, $bell);
    ok('...and the head of department is not', (int)$conn->query("SELECT COUNT(*) FROM portal_notifications WHERE user_id = $head AND event_type = 'access.given'")->fetchColumn() === 0);
    $mine = array_values(array_filter(AccessPortal::myAccess($conn, $staff)['access'], fn($a) => $a['service_id'] === $svc))[0] ?? null;
    ok('My access says who asked for it, and the request', $mine && $mine['requested_by'] === "$tag head" && $mine['request_id'] === $s1, $mine);

    $s2 = $ask($item, $head, null);
    ok('left empty, the request is for the person who asks (decision 3)', $row($s2)['access_recipient_user_id'] === null);

    // ---- nobody decides access for themselves ----
    echo "\n- neither of them decides a step\n";
    $sub = ['id' => 0, 'approval_status' => 'pending', 'approver_kind' => 'svc_owner', 'access_service_id' => $svc, 'submitted_by_user_id' => $head];
    $who = catalogueStepPeople($conn, $sub + ['access_recipient_user_id' => $owner]);
    ok('the owner asked FOR: the owner does not decide, the deputy does', !in_array($owner, $who['decide'], true) && in_array($deputy, $who['decide'], true), $who['decide']);
    $who = catalogueStepPeople($conn, ['approver_kind' => 'manager_rcpt', 'access_recipient_user_id' => $staff] + $sub);
    ok("the recipient's manager step: the member of staff's manager decides", $who['decide'] === [$boss] && $who['of'] === 'recipient', $who);
    $who = catalogueStepPeople($conn, ['approver_kind' => 'manager_rcpt', 'access_recipient_user_id' => $staff, 'submitted_by_user_id' => $boss] + $sub);
    ok('...and when that manager is the one asking, nobody can (fallback, else Stuck)', $who['decide'] === [] && $who['reason'] === 'no_manager');
    $who = catalogueStepPeople($conn, ['approver_kind' => 'manager_rcpt', 'access_recipient_user_id' => null, 'submitted_by_user_id' => $staff] + $sub);
    ok("with nobody else named it is the requester's own manager (decision 4)", $who['decide'] === [$boss] && $who['of'] === 'requester');
    $steps = catalogueNormaliseSteps($conn, [['name' => 'M', 'who' => 'manager', 'manager_of' => 'recipient']]);
    ok('a manager step keeps whose manager, and becomes its own kind on the request',
        ($steps[0]['manager_of'] ?? '') === 'recipient' && catalogueStepColumns($steps[0])['approver_kind'] === 'manager_rcpt');
    $item2 = $mkItem([['name' => 'Line manager', 'who' => 'manager', 'manager_of' => 'recipient']]);
    $s3 = $ask($item2, $head, $staff);
    ok("end to end: the request waits for the member of staff's manager", $row($s3)['approver_kind'] === 'manager_rcpt'
        && in_array($s3, array_column(catalogueUserApprovalsList($conn, $boss)['items'], 'id'), true));

    // ---- the search endpoint, as a portal user ----
    if ($url !== '') {
        $sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
        $fieldId = (int)$conn->query("SELECT id FROM form_fields WHERE form_id = $item")->fetchColumn();
        $call = function (int $uid, string $q) use ($url, $sessDir, $fieldId) {
            $sid = 'zz572' . bin2hex(random_bytes(6));
            file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $uid . ';');
            $ch = curl_init("$url/api/forms/lookup_search.php?field_id=$fieldId&q=" . urlencode($q));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30]);
            $r = json_decode((string)curl_exec($ch), true) ?: [];
            @unlink("$sessDir/sess_$sid");
            return $r;
        };
        $r = $call($head, $tag);
        $labels = array_column($r['results'] ?? [], 'label');
        ok('over HTTP: the head of department finds colleagues by name, not the hidden one', in_array("$tag staff", $labels, true) && !in_array("$tag hidden", $labels, true), $r);
        ok('over HTTP: somebody outside the group is told it is not available', empty($call($staff, $tag)['success']));
    } else {
        echo "  SKIP  HTTP checks (set FREEITSM_TEST_URL)\n";
    }
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($mailbox !== false) catalogueApprovalSettingSave($conn, 'forms_approval_mailbox_id', (string)$mailbox);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $grants = $in($conn->query("SELECT id FROM access_grants WHERE service_id IN ($svcs)")->fetchAll(PDO::FETCH_COLUMN));
    $conn->exec("DELETE FROM portal_notifications WHERE entity_type = 'access_grant' AND entity_id IN ($grants)");
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'access_service' AND entity_id IN ($svcs)");
    $conn->exec("UPDATE forms SET access_service_id = NULL WHERE id IN (" . $in($made['forms']) . ")");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    $tasks = $in(array_filter($made['tasks']));
    foreach (['task_history', 'task_comments'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE task_id IN ($tasks)"); } catch (Throwable $e) {} }
    try { $conn->exec("DELETE FROM notifications WHERE entity_type = 'task' AND entity_id IN ($tasks)"); } catch (Throwable $e) {}
    try { $conn->exec("DELETE FROM calendar_events WHERE task_id IN ($tasks)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM tasks WHERE id IN ($tasks)");
    $subs = $in($made['subs']);
    foreach (['form_submission_data', 'form_submission_approval_events', 'form_submission_votes'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE submission_id IN ($subs)"); } catch (Throwable $e) {} }
    try { $conn->exec("DELETE FROM portal_notifications WHERE entity_type = 'catalogue_request' AND entity_id IN ($subs)"); $conn->exec("DELETE FROM notifications WHERE entity_type = 'catalogue_request' AND entity_id IN ($subs)"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM form_submissions WHERE id IN ($subs)");
    $conn->exec("DELETE FROM form_fields WHERE form_id IN (" . $in($made['forms']) . ")");
    $conn->exec("DELETE FROM forms WHERE id IN (" . $in($made['forms']) . ")");
    $conn->exec("DELETE FROM knowledge_user_group_members WHERE group_id IN (" . $in($made['groups']) . ")");
    $conn->exec("DELETE FROM knowledge_user_groups WHERE id IN (" . $in($made['groups']) . ")");
    $conn->exec("DELETE FROM teams WHERE id IN (" . $in($made['teams']) . ")");
    $conn->exec("UPDATE users SET manager_id = NULL WHERE id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM tenants WHERE id IN (" . $in($made['tenants']) . ")");
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE '$tag%') + (SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM forms WHERE title LIKE '$tag%')")->fetchColumn();
    ok('everything it made is gone again', $left === 0, $left);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
