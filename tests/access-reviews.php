<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Access reviews (Access-Module-Design, stage 2) - the rules in includes/services/access_reviews.php.
 *
 *   - WHO REVIEWS: the owner; the deputy when the owner has gone; the named fallback when there is
 *     neither; the Access managers last; the saved order of rules is followed (answer 5)
 *   - STARTING: one item per service, one pending row per person with access, and the flags
 *     (left, moved, never, directory, self); nothing starts by itself while the switch is off
 *   - DECIDING: only the reviewer (or whoever answers for the service); a decision is written once;
 *     Remove needs a reason and becomes a real removal; the item finishes only when every removal
 *     has happened (honesty rule 2); Keep everyone only when allowed, one row per person, never
 *     the reviewer's own; a reason to keep when the setting says so
 *   - ACCESS MANAGERS decide only when allowed - or the reviewer's own access, always
 *   - "goes through the service's own approval": a removal decided by someone other than the
 *     owner waits for the owner (answer 6)
 *   - reassigning, the schedule (each service / one for all), the CSV (formula-safe), the dry run
 *     writes nothing, settings changes are logged
 *   - over HTTP: the portal lists an owner's review and refuses it to someone else
 *
 * ZZ fixtures (people, a team, services, a review), all removed afterwards; settings put back.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/access-reviews.php
 *
 * @wiki Access-Module-Design
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/access_reviews.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}
/** The ServiceError message a call throws, or '' when it does not throw. */
function refused(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'refused'; } }

echo "\nAccess reviews\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
if (!AccessReviewsService::ready($conn)) exit("Run Database Verification first.\n");
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$tag = 'ZZrev' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => [], 'campaigns' => []];
$sessions = [];
$savedSettings = [];
$savedMonths = $conn->query('SELECT id, review_months FROM access_services')->fetchAll(PDO::FETCH_KEY_PAIR);   // put back exactly
// The settings this test saves write Access audit rows (service_id NULL) - removed at the end.
$auditFrom = 0;
try { $auditFrom = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM access_audit')->fetchColumn(); } catch (Throwable $e) {}
foreach (array_keys(AccessReviewsService::DEFAULTS) as $k) {
    $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]);
    $v = $s->fetchColumn(); $savedSettings[$k] = $v === false ? null : $v;
}
$set = function (array $kv) use ($conn) {
    foreach ($kv as $k => $v) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};

try {
    $set(AccessReviewsService::DEFAULTS);   // every test starts from the defaults
    $person = function (string $n, int $active = 1) use ($conn, $tag, $tenant, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, ?, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $active, $tenant]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $owner = $person('owner'); $deputy = $person('deputy'); $fallback = $person('fallback'); $stranger = $person('stranger');
    $stays = $person('stays'); $leaver = $person('leaver', 0); $mover = $person('mover'); $formula = $person('formula');
    $conn->prepare("UPDATE users SET display_name = ? WHERE id = ?")->execute(['=HYPERLINK("x")', $formula]);
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $svc = function (string $n, ?int $own, ?int $dep) use ($conn, $actor, $tag, $tenant, $team, &$made): int {
        return $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag $n", 'tenant_id' => $tenant, 'owner_user_id' => $own, 'deputy_user_id' => $dep,
            'groups' => [['method' => 'manual', 'label' => "$tag share", 'manual_team_id' => $team]]]);
    };
    $sA = $svc('Finance', $owner, $deputy);
    $sB = $svc('Nobody', null, null);
    $grant = function (int $sid, int $uid, string $source = 'analyst', string $when = '-100 days') use ($conn): int {
        $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_datetime) VALUES (?, ?, 'active', ?, ?)")
             ->execute([$sid, $uid, $source, gmdate('Y-m-d H:i:s', strtotime($when))]);
        return (int)$conn->lastInsertId();
    };
    foreach ([$stays, $leaver, $mover, $formula, $owner] as $u) $grant($sA, $u);
    $gDir = $grant($sA, $deputy, 'directory');
    $grant($sB, $stays);
    $conn->prepare("INSERT INTO user_audit (user_id, field_name, old_value, new_value, created_datetime) VALUES (?, 'department', 'Finance', 'Sales', ?)")
         ->execute([$mover, gmdate('Y-m-d H:i:s', strtotime('-10 days'))]);

    echo "\nWho reviews\n";
    $row = fn(int $id) => $conn->query("SELECT * FROM access_services WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    $S = AccessReviewsService::settings($conn);
    ok('the owner reviews', AccessReviewsService::reviewerFor($conn, $row($sA), $S) === ['user', $owner, null, 'owner']);
    ok('a service with nobody goes to the Access managers', AccessReviewsService::reviewerFor($conn, $row($sB), $S)[0] === 'managers');
    $set(['access_review_fallback' => json_encode([$tenant => $fallback])]);
    ok('...or to the named fallback reviewer, once there is one', AccessReviewsService::reviewerFor($conn, $row($sB), AccessReviewsService::settings($conn)) === ['user', $fallback, null, 'fallback']);
    $set(['access_review_rules' => json_encode(['deputy', 'owner', 'managers'])]);
    ok('the saved order of rules is followed (deputy first)', AccessReviewsService::reviewerFor($conn, $row($sA), AccessReviewsService::settings($conn))[3] === 'deputy');
    $set(['access_review_rules' => AccessReviewsService::DEFAULTS['access_review_rules']]);
    $conn->prepare("UPDATE users SET is_active = 0 WHERE id = ?")->execute([$owner]);
    ok('an owner who has left: the deputy', AccessReviewsService::reviewerFor($conn, $row($sA), AccessReviewsService::settings($conn))[3] === 'deputy');
    $conn->prepare("UPDATE users SET is_active = 1 WHERE id = ?")->execute([$owner]);

    echo "\nStarting\n";
    $conn->prepare("UPDATE access_services SET review_months = 0 WHERE id <> ?")->execute([$sA]);   // only ours can be due
    ok('nothing starts by itself while the switch is off', AccessReviewsService::runScheduled($conn, true)['started'] === 0);
    $set(['access_reviews_enabled' => '1']);
    ok('switched on, the dry run sees our service due', AccessReviewsService::runScheduled($conn, true)['started'] === 1);
    $before = (int)$conn->query("SELECT COUNT(*) FROM access_review_campaigns")->fetchColumn();
    AccessReviewsService::runScheduled($conn, true);
    ok('...and a dry run writes nothing', (int)$conn->query("SELECT COUNT(*) FROM access_review_campaigns")->fetchColumn() === $before);
    $set(['access_reviews_enabled' => '0']);
    $cid = $made['campaigns'][] = AccessReviewsService::start($conn, [$sA, $sB], 14, $admin, false, "$tag review");
    $items = AccessReviewsService::campaignItems($conn, $cid);
    $iA = (int)array_values(array_filter($items, fn($i) => (int)$i['service_id'] === $sA))[0]['id'];
    $L = AccessReviewsService::loadItem($conn, $iA);
    $by = []; foreach ($L['people'] as $p) $by[$p['user_id']] = $p;
    ok('one pending row per person with access', count($L['people']) === 6 && !array_filter($L['people'], fn($p) => $p['decision'] !== 'pending'));
    ok('flags: left', in_array('left', $by[$leaver]['flags'], true));
    ok('flags: moved (department changed after the access was given)', in_array('moved', $by[$mover]['flags'], true) && !in_array('moved', $by[$stays]['flags'], true));
    ok('flags: never reviewed, and found in the directory', in_array('never', $by[$stays]['flags'], true) && in_array('directory', $by[$deputy]['flags'], true));
    ok("flags: the reviewer's own access", in_array('self', $by[$owner]['flags'], true));
    ok('the list is marked as FreeITSM\'s record only (a by-hand group)', $L['item']['trust'] === 'record');
    ok('the service with the named fallback went to them', (int)array_values(array_filter($items, fn($i) => (int)$i['service_id'] === $sB))[0]['reviewer_user_id'] === $fallback);

    echo "\nDeciding\n";
    $dId = fn(int $uid) => $by[$uid]['id'];
    ok('someone who does not answer for the service cannot decide', refused(fn() => AccessReviewsService::decide($conn, $dId($stays), 'keep', '', ['user' => $stranger])) !== '');
    ok('the owner cannot decide their own access', refused(fn() => AccessReviewsService::decide($conn, $dId($owner), 'keep', '', ['user' => $owner])) !== '');
    AccessReviewsService::decide($conn, $dId($stays), 'keep', '', ['user' => $owner]);
    ok('the owner keeps someone', $conn->query("SELECT decision FROM access_review_decisions WHERE id = " . $dId($stays))->fetchColumn() === 'keep');
    ok('a decision is written once: a second one is refused', refused(fn() => AccessReviewsService::decide($conn, $dId($stays), 'remove', 'x', ['user' => $owner])) !== ''
        && $conn->query("SELECT decision FROM access_review_decisions WHERE id = " . $dId($stays))->fetchColumn() === 'keep');
    ok('Remove needs a reason', refused(fn() => AccessReviewsService::decide($conn, $dId($leaver), 'remove', '  ', ['user' => $owner])) !== '');
    AccessReviewsService::decide($conn, $dId($leaver), 'remove', 'Has left', ['user' => $owner]);
    $g = $conn->query("SELECT g.state, g.removal_source, d.removal_state FROM access_review_decisions d JOIN access_grants g ON g.id = d.grant_id WHERE d.id = " . $dId($leaver))->fetch(PDO::FETCH_ASSOC);
    ok('Remove is a real removal through the normal path (source review)', $g['state'] === 'removing' && $g['removal_source'] === 'review' && $g['removal_state'] === 'pending', $g);
    ok('an Access manager cannot decide while the setting is off (a row still pending)', refused(fn() => AccessReviewsService::decide($conn, $dId($mover), 'keep', '', ['analyst' => $admin])) !== ''
        && $conn->query("SELECT decision FROM access_review_decisions WHERE id = " . $dId($mover))->fetchColumn() === 'pending');
    ok('Keep everyone is refused while the setting is off', refused(fn() => AccessReviewsService::keepAll($conn, $iA, ['user' => $owner])) !== '');
    $set(['access_review_reason_keep' => '1']);
    ok('with a reason required, Keep without one is refused', refused(fn() => AccessReviewsService::decide($conn, $dId($mover), 'keep', '', ['user' => $owner])) !== '');
    $set(['access_review_reason_keep' => '0', 'access_review_keep_all' => '1']);
    $kept = AccessReviewsService::keepAll($conn, $iA, ['user' => $owner]);
    $rows = $conn->query("SELECT user_id, decision, via_keep_all FROM access_review_decisions WHERE item_id = $iA")->fetchAll(PDO::FETCH_UNIQUE);
    ok('Keep everyone: one decision per person, marked, never the reviewer\'s own', $kept === 3 && $rows[$mover]['via_keep_all'] == 1
        && $rows[$owner]['decision'] === 'pending' && $rows[$leaver]['decision'] === 'remove', [$kept, $rows]);

    echo "\nAccess managers\n";
    AccessReviewsService::decide($conn, $dId($owner), 'keep', 'Owns it', ['analyst' => $admin]);
    ok("...but decides the reviewer's own access", $conn->query("SELECT decided_by_analyst_id FROM access_review_decisions WHERE id = " . $dId($owner))->fetchColumn() == $admin);

    echo "\nFinishing\n";
    $item = fn() => $conn->query("SELECT state FROM access_review_items WHERE id = $iA")->fetchColumn();
    AccessReviewsService::settleItem($conn, $iA);
    ok('every row decided, but a removal still under way: the item stays open (honesty rule 2)', $item() === 'open');
    $conn->prepare("UPDATE access_grants SET state = 'removed', removed_datetime = UTC_TIMESTAMP() WHERE id = (SELECT grant_id FROM access_review_decisions WHERE id = ?)")->execute([$dId($leaver)]);
    AccessReviewsService::settleItem($conn, $iA);
    ok('the removal done: the item is done', $item() === 'done'
        && $conn->query("SELECT removal_state FROM access_review_decisions WHERE id = " . $dId($leaver))->fetchColumn() === 'done');

    echo "\nThrough the owner's approval, handing over, the record\n";
    $iB = (int)array_values(array_filter(AccessReviewsService::campaignItems($conn, $cid), fn($i) => (int)$i['service_id'] === $sB))[0]['id'];
    $conn->prepare("UPDATE access_services SET owner_user_id = ? WHERE id = ?")->execute([$owner, $sB]);   // an owner now, but the fallback reviews
    $set(['access_review_removal' => 'giveup']);
    $dB = (int)$conn->query("SELECT id FROM access_review_decisions WHERE item_id = $iB")->fetchColumn();
    AccessReviewsService::decide($conn, $dB, 'remove', 'Not needed', ['user' => $fallback]);
    $req = $conn->query("SELECT r.waits_for, r.approver_user_id, d.removal_state FROM access_requests r JOIN access_review_decisions d ON d.grant_id = r.grant_id WHERE d.id = $dB")->fetch(PDO::FETCH_ASSOC);
    ok("'through the service's own approval': it waits for the owner", $req && $req['waits_for'] === 'owner' && (int)$req['approver_user_id'] === $owner && $req['removal_state'] === 'request', $req);
    $set(['access_review_removal' => 'direct']);
    AccessReviewsService::reassign($conn, $iB, $stranger, $admin);
    $r = $conn->query("SELECT reviewer_user_id, reviewer_rule FROM access_review_items WHERE id = $iB")->fetch(PDO::FETCH_ASSOC);
    ok('handing a review to someone else', (int)$r['reviewer_user_id'] === $stranger && $r['reviewer_rule'] === 'reassigned');
    $csv = AccessReviewsService::campaignCsv($conn, $cid);
    $cell = array_values(array_filter($csv, fn($row) => str_contains((string)$row[1], 'HYPERLINK')))[0][1] ?? '';
    ok('the CSV for auditors is formula-safe', str_starts_with($cell, "'="), $cell);

    echo "\nKeep at least\n";
    $sC = $svc('Kept', $owner, null);
    $sD = $svc('Kept, nobody', null, null);
    $conn->prepare("UPDATE access_services SET min_members = 2 WHERE id IN (?, ?)")->execute([$sC, $sD]);
    $grant($sC, $stays); $grant($sC, $mover); $grant($sD, $stays); $grant($sD, $mover);
    $cid2 = $made['campaigns'][] = AccessReviewsService::start($conn, [$sC, $sD], 14, $admin, false, "$tag kept");
    $pick = function (int $sid, int $uid) use ($conn, $cid2): int {
        $s = $conn->prepare("SELECT d.id FROM access_review_decisions d JOIN access_review_items i ON i.id = d.item_id WHERE i.campaign_id = ? AND i.service_id = ? AND d.user_id = ?");
        $s->execute([$cid2, $sid, $uid]);
        return (int)$s->fetchColumn();
    };
    AccessReviewsService::decide($conn, $pick($sC, $mover), 'remove', 'Moved on', ['user' => $owner]);
    $h = $conn->query("SELECT g.state, d.removal_state FROM access_review_decisions d JOIN access_grants g ON g.id = d.grant_id WHERE d.id = " . $pick($sC, $mover))->fetch(PDO::FETCH_ASSOC);
    ok('a removal that would break Keep at least is held for the owner, not made', $h['state'] === 'active' && $h['removal_state'] === 'request', $h);
    ok('...and with no owner to hold it for, Remove is refused and nothing is written',
        refused(fn() => AccessReviewsService::decide($conn, $pick($sD, $mover), 'remove', 'Moved on', ['user' => $fallback])) !== ''
        && $conn->query("SELECT decision FROM access_review_decisions WHERE id = " . $pick($sD, $mover))->fetchColumn() === 'pending');

    echo "\nSchedule and settings\n";
    $conn->prepare("UPDATE access_services SET review_months = 3 WHERE id = ?")->execute([$sA]);
    $conn->prepare("UPDATE access_review_campaigns SET started_datetime = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', strtotime('-100 days')), $cid]);
    $due = AccessReviewsService::dueServiceIds($conn, AccessReviewsService::settings($conn));
    ok('reviewed 100 days ago, every 3 months: due again', in_array($sA, $due, true));
    $set(['access_review_schedule_mode' => 'all', 'access_review_all_months' => '6']);
    ok('one schedule for all, every 6 months: not due yet', !in_array($sA, AccessReviewsService::dueServiceIds($conn, AccessReviewsService::settings($conn)), true));
    $logs = (int)$conn->query("SELECT COUNT(*) FROM system_logs WHERE log_type = 'access_review_settings'")->fetchColumn();
    AccessReviewsService::saveSettings($conn, ['access_review_days' => '21', 'access_review_rules' => '["nonsense","owner"]'], $admin);
    $S = AccessReviewsService::settings($conn);
    ok('saving checks values: an unknown rule is dropped', $S['access_review_days'] === '21' && AccessReviewsService::rules($S) === ['owner'], AccessReviewsService::rules($S));
    ok('...and the change is logged', (int)$conn->query("SELECT COUNT(*) FROM system_logs WHERE log_type = 'access_review_settings'")->fetchColumn() === $logs + 1);

    if ($url === '') {
        echo "  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nThe portal\n";
        $cid2 = $made['campaigns'][] = AccessReviewsService::start($conn, [$sA], 14, $admin, false, "$tag second");
        $item2 = (int)$conn->query("SELECT id FROM access_review_items WHERE campaign_id = $cid2")->fetchColumn();
        $as = function (int $uid, string $q) use ($url, $sessDir, &$sessions): array {
            if (!isset($sessions[$uid])) {
                $sid = 'zzrev' . bin2hex(random_bytes(6));
                file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $uid . ';ss_user_name|s:2:"zz";csrf_token|s:64:"' . str_repeat('a', 64) . '";');
                $sessions[$uid] = $sid;
            }
            $ch = curl_init("$url/api/self-service/access.php?$q");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sessions[$uid], CURLOPT_TIMEOUT => 30]);
            $b = (string)curl_exec($ch); curl_close($ch);
            return json_decode($b, true) ?: ['raw' => $b];
        };
        $r = $as($owner, 'view=reviews');
        ok("the owner sees the review waiting", (bool)array_filter($r['reviews'] ?? [], fn($x) => $x['id'] === $item2), $r);
        $r = $as($owner, "view=review&item=$item2");
        $self = array_values(array_filter($r['people'] ?? [], fn($p) => $p['user_id'] === $owner))[0] ?? null;
        ok("...opens it, and may not decide their own access", ($r['success'] ?? false) && $self && $self['may_decide'] === false, $self);
        $r = $as($stranger, "view=review&item=$item2");
        ok('someone else is refused it', ($r['success'] ?? true) === false);
    }
} finally {
    foreach ($sessions as $sid) @unlink("$sessDir/sess_$sid");
    try { $conn->exec("DELETE FROM access_audit WHERE service_id IS NULL AND id > $auditFrom"); } catch (Throwable $e) {}
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $conn->exec("DELETE FROM access_review_decisions WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_review_items WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_review_campaigns WHERE id IN (" . $in($made['campaigns']) . ")");
    $conn->exec("DELETE FROM access_requests WHERE service_id IN ($svcs)");
    $tasks = $conn->query("SELECT task_id FROM access_changes WHERE service_id IN ($svcs) AND task_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    if ($tasks) {
        $tl = $in($tasks);
        foreach (['task_history', 'task_comments'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE task_id IN ($tl)"); } catch (Throwable $e) {} }
        try { $conn->exec("DELETE FROM notifications WHERE entity_type = 'task' AND entity_id IN ($tl)"); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM tasks WHERE id IN ($tl)");
    }
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    $conn->exec("DELETE FROM user_audit WHERE user_id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $conn->exec("DELETE FROM teams WHERE id IN (" . $in($made['teams']) . ")");
    $put = $conn->prepare('UPDATE access_services SET review_months = ? WHERE id = ?');
    foreach ($savedMonths as $sid => $m) $put->execute([$m, $sid]);
    foreach ($savedSettings as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
    }
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE '$tag%') + (SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM access_review_campaigns WHERE name LIKE '$tag%')")->fetchColumn();
    ok('cleaned up, settings put back', $left === 0, $left);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
