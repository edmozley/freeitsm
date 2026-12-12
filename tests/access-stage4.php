<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Access, stage 4 (Access-Module-Design).
 *
 *   - A KNOWLEDGE ARTICLE per service: saved and read back with its title; an article that does
 *     not exist is refused; the change is in the audit trail; My access links it only for a
 *     person who may read it on the portal (an internal article is never linked - the control)
 *   - PEOPLE: a person's Access section lists what they have, within the reader's companies
 *   - ACCESS FOR A LIMITED TIME: the giver's date, else the service's "Access lasts", else none; a
 *     past or false date is refused; changing it is audited; the owner may not change it on a
 *     service needing a second approval; the daily run reminds once (a failed send is given
 *     back) and removes on the day through the normal path (source 'expired'); a dry run
 *     changes nothing
 *   - A POLICY FIRST: given without having accepted it, the access waits (state 'policy') with no
 *     change to any group, and the policy is assigned to that one person; removing them while
 *     waiting just closes it; accepting the policy gives the access the normal way; somebody who
 *     has already accepted it gets the access at once; a retired policy holds nothing up
 *
 * ZZ fixtures (people, a team, services, articles) removed afterwards.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/access-stage4.php
 *
 * @wiki Access-Services-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/service_context.php';
require_once 'includes/services/access_portal.php';
require_once 'includes/services/access_reviews.php';
require_once 'includes/lms/policies.php';
require_once 'includes/lms_access.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}
/** The ServiceError message a call throws, or '' when it does not throw. */
function refused(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'refused'; } }

echo "\nAccess stage 4\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
if (!AccessServicesService::kbColReady($conn)) exit("Run Database Verification first.\n");

$tag = 'ZZs4' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => [], 'articles' => [], 'courses' => []];

try {
    $person = function (string $n) use ($conn, $tag, $tenant, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $tenant]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $owner = $person('owner'); $member = $person('member');
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $article = function (string $title, string $audience) use ($conn, $tag, $admin, $tenant, &$made): int {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, audience, tenant_id, created_datetime) VALUES (?, '<p>How to</p>', ?, 1, ?, ?, UTC_TIMESTAMP())")
             ->execute(["$tag $title", $admin, $audience, $tenant]);
        return $made['articles'][] = (int)$conn->lastInsertId();
    };
    $pub = $article('Mapping the share', 'customer');
    $internal = $article('Server notes', 'internal');
    $sid = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Share", 'tenant_id' => $tenant, 'owner_user_id' => $owner,
        'groups' => [['method' => 'manual', 'label' => "$tag group", 'manual_team_id' => $team]]]);
    $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_datetime) VALUES (?, ?, 'active', 'analyst', UTC_TIMESTAMP())")->execute([$sid, $member]);

    echo "\nA Knowledge article per service\n";
    ok('a service has no article to start with', AccessServicesService::load($conn, $actor, $sid)['knowledge_article'] === null);
    ok('an article that does not exist is refused', refused(fn() => AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => 999999999])) !== '');
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => $pub]);
    $k = AccessServicesService::load($conn, $actor, $sid)['knowledge_article'];
    ok('saved and read back with its title', ($k['id'] ?? 0) === $pub && ($k['title'] ?? '') === "$tag Mapping the share", $k);
    $aud = $conn->query("SELECT new_value FROM access_audit WHERE service_id = $sid AND field_name = 'knowledge_article' ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('the audit trail records it by title', $aud === "$tag Mapping the share", $aud);
    $mine = array_values(array_filter(AccessPortal::myAccess($conn, $member)['access'], fn($a) => $a['service_id'] === $sid))[0] ?? null;
    ok('My access links a customer article the member may read', ($mine['article_id'] ?? null) === $pub, $mine);
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => $internal]);
    $mine = array_values(array_filter(AccessPortal::myAccess($conn, $member)['access'], fn($a) => $a['service_id'] === $sid))[0] ?? null;
    ok('CONTROL: an internal article is never linked on the portal', $mine && $mine['article_id'] === null, $mine);
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => 0]);
    ok('clearing it leaves no article', AccessServicesService::load($conn, $actor, $sid)['knowledge_article'] === null);

    echo "\nA person's Access section in People\n";
    $rows = AccessServicesService::forPerson($conn, $member, null);
    ok('lists the service they have', count($rows) === 1 && $rows[0]['service_id'] === $sid && $rows[0]['state'] === 'active', $rows);
    ok('a reader limited to another company does not see it', AccessServicesService::forPerson($conn, $member, [$tenant + 100000]) === []);
    require_once 'includes/people.php';
    $d = personDetail($conn, $admin, $member);
    ok('the person page carries an Access section for an Access manager', ($d['sections']['access']['total'] ?? null) === 1, array_keys($d['sections'] ?? []));

    echo "\nAccess for a limited time\n";
    $ends = fn(int $gid) => substr((string)$conn->query("SELECT expires_at FROM access_grants WHERE id = $gid")->fetchColumn(), 0, 10);
    $another = $person('another'); $third = $person('third');
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'default_days' => 90]);
    ok("the service's Access lasts is saved", AccessServicesService::load($conn, $actor, $sid)['default_days'] === 90);
    $r = AccessServicesService::grant($conn, $sid, $another, ['source' => 'analyst', 'by_analyst_id' => $admin]);
    ok('given with no date: it ends after the service\'s 90 days', $ends($r['grant_id']) === gmdate('Y-m-d', strtotime('+90 days')), $ends($r['grant_id']));
    $until = gmdate('Y-m-d', strtotime('+10 days'));
    $r2 = AccessServicesService::grant($conn, $sid, $third, ['source' => 'analyst', 'by_analyst_id' => $admin, 'until' => $until]);
    ok("the giver's own date wins", $ends($r2['grant_id']) === $until);
    ok('a date in the past is refused', refused(fn() => AccessServicesService::setEnd($conn, $r2['grant_id'], gmdate('Y-m-d', strtotime('-1 day')), ['analyst' => $admin])) !== '');
    ok('a date that does not exist is refused', refused(fn() => AccessServicesService::setEnd($conn, $r2['grant_id'], '2026-02-30', ['analyst' => $admin])) !== '');
    AccessServicesService::setEnd($conn, $r2['grant_id'], '', ['analyst' => $admin]);
    ok('No end clears it', $ends($r2['grant_id']) === '');
    $aud = $conn->query("SELECT old_value, new_value FROM access_audit WHERE service_id = $sid AND field_name = 'access_ends' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('the change is in the audit trail, by name', $aud && str_contains($aud['old_value'], "$tag third: $until") && str_contains($aud['new_value'], "$tag third: -"), $aud);

    $conn->prepare("UPDATE access_services SET owner_change_mode = 'manager' WHERE id = ?")->execute([$sid]);
    ok('the owner may not change it on a service needing a second approval', refused(fn() => AccessPortal::setEnd($conn, $owner, $r2['grant_id'], $until)) !== '');
    $conn->prepare("UPDATE access_services SET owner_change_mode = 'immediate' WHERE id = ?")->execute([$sid]);
    AccessPortal::setEnd($conn, $owner, $r2['grant_id'], $until);
    ok('...and may on one that does not', $ends($r2['grant_id']) === $until);
    ok('someone who does not own it may not', refused(fn() => AccessPortal::setEnd($conn, $member, $r2['grant_id'], $until)) !== '');

    // The daily run: one grant due a reminder (ends in 3 days), one whose day has come.
    $conn->prepare("UPDATE access_grants SET state = 'active', granted_datetime = UTC_TIMESTAMP(), expires_at = ?, expiry_reminded_datetime = NULL WHERE id = ?")->execute([gmdate('Y-m-d', strtotime('+3 days')) . ' 00:00:00', $r2['grant_id']]);
    $conn->prepare("UPDATE access_grants SET state = 'active', granted_datetime = UTC_TIMESTAMP(), expires_at = ? WHERE id = ?")->execute([gmdate('Y-m-d') . ' 00:00:00', $r['grant_id']]);
    $set = AccessReviewsService::settings($conn);
    $dry = ['started' => 0, 'sent' => 0, 'failed' => 0, 'no_email' => 0];
    AccessReviewsService::runExpiry($conn, $set, true, $dry);
    $st = fn(int $gid) => $conn->query("SELECT state FROM access_grants WHERE id = $gid")->fetchColumn();
    ok('a dry run counts the ending and the reminder, and changes nothing', $dry['ended'] >= 1 && $dry['ending_reminded'] >= 1 && $st($r['grant_id']) === 'active', $dry);
    $real = ['started' => 0, 'sent' => 0, 'failed' => 0, 'no_email' => 0];
    AccessReviewsService::runExpiry($conn, $set, false, $real);
    $g = $conn->query("SELECT state, removal_source FROM access_grants WHERE id = {$r['grant_id']}")->fetch(PDO::FETCH_ASSOC);
    ok('on the day, the access is removed through the normal path (source expired)', in_array($g['state'], ['removing', 'removed'], true) && $g['removal_source'] === 'expired', $g);
    $rem = $conn->query("SELECT expiry_reminded_datetime FROM access_grants WHERE id = {$r2['grant_id']}")->fetchColumn();
    ok('the reminder is sent once - or, if every send failed, given back to try again', ($real['sent'] > 0 && $rem !== null) || ($real['sent'] === 0 && $real['failed'] > 0 && $rem === null), [$real, $rem]);
    ok('the grant that is not due stays', $st($r2['grant_id']) === 'active');

    echo "\nA policy to accept first\n";
    // A policy needs an article meant for everyone: no company, published, not on an access list.
    $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, audience, tenant_id, created_datetime) VALUES (?, '<p>Rules</p>', ?, 1, 'customer', NULL, UTC_TIMESTAMP())")
         ->execute(["$tag Acceptable use", $admin]);
    $polArticle = $made['articles'][] = (int)$conn->lastInsertId();
    $course = $made['courses'][] = lmsPolicyCreate($conn, $polArticle, "$tag Acceptable use", '', $admin);
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'policy_course_id' => $course, 'default_days' => 0]);
    ok('a policy that does not exist is refused', refused(fn() => AccessServicesService::save($conn, $actor, ['id' => $sid, 'policy_course_id' => 999999999])) !== '');
    $fourth = $person('fourth');
    $changes = fn(int $gid) => (int)$conn->query("SELECT COUNT(*) FROM access_changes WHERE grant_id = $gid")->fetchColumn();
    $w = AccessServicesService::grant($conn, $sid, $fourth, ['source' => 'analyst', 'by_analyst_id' => $admin]);
    ok('given without having accepted it: the access waits, with no change to any group', $w['state'] === 'policy' && $st($w['grant_id']) === 'policy' && $changes($w['grant_id']) === 0, $w);
    ok('...and the policy is assigned to that one person', lmsCourseAssignedTo($conn, LmsLearner::user($fourth), $course));
    AccessServicesService::settleGrant($conn, $w['grant_id']);
    ok('settling a waiting grant leaves it waiting', $st($w['grant_id']) === 'policy');
    AccessServicesService::remove($conn, $w['grant_id'], ['source' => 'analyst', 'reason' => 'Not needed', 'by_analyst_id' => $admin]);
    ok('removing someone still waiting just closes it - nothing to undo', $st($w['grant_id']) === 'removed' && $changes($w['grant_id']) === 0);
    $w = AccessServicesService::grant($conn, $sid, $fourth, ['source' => 'analyst', 'by_analyst_id' => $admin]);
    $pc = lmsPolicyCourse($conn, $course);
    lmsPolicyAccept($conn, LmsLearner::user($fourth), $course, (int)$pc['article_version'], null, null);
    ok('accepting the policy gives the access the normal way', in_array($st($w['grant_id']), ['adding', 'active'], true) && $changes($w['grant_id']) > 0, [$st($w['grant_id']), $changes($w['grant_id'])]);
    $fifth = $person('fifth');
    lmsPolicyAccept($conn, LmsLearner::user($fifth), $course, (int)$pc['article_version'], null, null);
    $w5 = AccessServicesService::grant($conn, $sid, $fifth, ['source' => 'analyst', 'by_analyst_id' => $admin]);
    ok('somebody who has already accepted it gets the access at once', $w5['state'] !== 'policy', $w5);
    $conn->prepare('UPDATE lms_courses SET is_active = 0 WHERE id = ?')->execute([$course]);
    $sixth = $person('sixth');
    $w6 = AccessServicesService::grant($conn, $sid, $sixth, ['source' => 'analyst', 'by_analyst_id' => $admin]);
    ok('a retired policy holds nothing up', $w6['state'] !== 'policy', $w6);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $conn->exec("DELETE FROM access_audit WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_requests WHERE service_id IN ($svcs)");
    // A by-hand group makes a task per change - removed with the changes.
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
    $cs = $in($made['courses']);
    foreach (['lms_policy_acceptances', 'lms_progress', 'lms_course_assignments', 'lms_reminders_sent', 'lms_assignment_reached'] as $tbl) {
        try { $conn->exec("DELETE FROM $tbl WHERE course_id IN ($cs)"); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM lms_courses WHERE id IN ($cs)");
    $conn->exec('DELETE FROM knowledge_articles WHERE id IN (' . $in($made['articles']) . ')');
    $conn->exec('DELETE FROM teams WHERE id IN (' . $in($made['teams']) . ')');
    $conn->exec('DELETE FROM users WHERE id IN (' . $in($made['users']) . ')');
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
