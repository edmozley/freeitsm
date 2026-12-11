<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Policies (Policies-Design, stage 1): a kind of LMS course that is a Knowledge article, and the
 * record of who accepted which version.
 *
 * ZZ fixtures - two articles (one published and shared, one on an access list), a learning group
 * of two analysts and an assignment - all removed afterwards, including on failure. Covers:
 *   - only a published article meant for everyone can become a policy (draft, binned and
 *     restricted ones refused - the restricted one is the leak this exists to stop)
 *   - accepting records the VERSION on screen, refuses one that has changed, marks progress
 *   - a minor change (a new article version, nothing else) leaves acceptances standing - the
 *     TRAP in includes/lms/policies.php - and "everyone must accept again" does not: progress
 *     reset, deadline moved, logged, old acceptance kept against its version
 *   - overdue, who may ask everyone again (manager, owner, nobody else), the report and history
 *   - the API, as an administrator over HTTP (when a URL is given): the learner view, accept,
 *     the stale-version refusal, the report, the CSV with a formula-safe name
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/lms-policies.php [http://localhost/freeitsm-prtest]
 *
 * @wiki Policies-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/rbac.php';
require_once 'includes/lms/policies.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- " . substr($detail, 0, 400) : '') . "\n"; }
}
/** Runs $fn and returns the InvalidArgumentException message it threw, or null. */
function refused(callable $fn): ?string { try { $fn(); return null; } catch (InvalidArgumentException $e) { return $e->getMessage(); } }

echo "\nPolicies: sign-off and acceptance\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
}
$url = isset($argv[1]) ? rtrim($argv[1], '/') : (getenv('FREEITSM_TEST_URL') ?: null);
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$others = $conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
$nonManager = null;
foreach ($others as $o) if (!lmsCanManage($conn, (int)$o)) { $nonManager = (int)$o; break; }
if (!$nonManager) exit("Needs an active analyst who is not an LMS manager.\n");

$art = []; $courses = []; $group = 0; $sessFile = null;
$t0 = $conn->query("SELECT COALESCE(MAX(id), 0) FROM system_logs")->fetchColumn();
try {
    $newArt = function (string $title, array $extra = []) use ($conn, $admin, &$art): int {
        $cols = array_merge(['title' => $title, 'body' => '<p>ZZ policy text <strong>must</strong> be followed.</p>', 'author_id' => $admin,
                             'is_published' => 1, 'version' => 1, 'owner_id' => $admin], $extra);
        $conn->prepare("INSERT INTO knowledge_articles (" . implode(',', array_keys($cols)) . ", created_datetime, modified_datetime)
                        VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ", UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute(array_values($cols));
        return $art[] = (int)$conn->lastInsertId();
    };
    $ok   = $newArt('ZZ Acceptable Use Policy');
    $rest = $newArt('ZZ Restricted policy', ['is_restricted' => 1]);
    $draft = $newArt('ZZ Draft policy', ['is_published' => 0]);

    echo "\nWhich articles can be a policy\n";
    ok('a draft is refused', refused(fn() => lmsPolicyCreate($conn, $draft, '', '', $admin)) === t('lms.policy.err_draft'));
    ok('an article on an access list is refused (it would be shown to everyone assigned)',
        refused(fn() => lmsPolicyCreate($conn, $rest, '', '', $admin)) === t('lms.policy.err_restricted'));
    $eligible = $conn->query("SELECT id FROM knowledge_articles WHERE id IN ($ok, $rest)" . lmsPolicyEligibleSql($conn))->fetchAll(PDO::FETCH_COLUMN);
    ok('the picker list has the shared one and not the restricted one', array_map('intval', $eligible) === [$ok]);
    $cid = lmsPolicyCreate($conn, $ok, '', 'ZZ', $admin);
    $courses[] = $cid;
    $c = lmsPolicyCourse($conn, $cid);
    ok('a policy takes the article\'s title and version 1 is in force', $c && $c['title'] === 'ZZ Acceptable Use Policy' && (int)$c['policy_version'] === 1 && $c['content_type'] === 'policy');

    // Two analysts in a ZZ learning group, assigned with a deadline in 10 days.
    $conn->prepare("INSERT INTO lms_learning_groups (name, description, is_active, created_by_id, created_datetime, updated_datetime) VALUES ('ZZ policy group', 'ZZ', 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$admin]);
    $group = (int)$conn->lastInsertId();
    foreach ([$admin, $nonManager] as $a) $conn->prepare("INSERT INTO lms_learning_group_members (group_id, analyst_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$group, $a]);
    $conn->prepare("INSERT INTO lms_course_assignments (course_id, target_type, group_id, deadline, assigned_by_id, created_datetime) VALUES (?, 'learning_group', ?, DATE_ADD(CURDATE(), INTERVAL 10 DAY), ?, UTC_TIMESTAMP())")->execute([$cid, $group, $admin]);

    $state = function () use ($conn, $cid): array { $o = []; foreach (lmsPolicyReport($conn, $cid) as $r) $o[$r['learner_id']] = $r['state']; return $o; };
    $A = LmsLearner::analyst($nonManager);

    echo "\nAccepting\n";
    ok('both are outstanding to start with', $state() === [$admin => 'outstanding', $nonManager => 'outstanding'], json_encode($state()));
    ok('a version that is not the one on screen is refused, and nothing is recorded',
        refused(fn() => lmsPolicyAccept($conn, $A, $cid, 2, '127.0.0.1', 'ZZ')) === t('lms.policy.err_changed')
        && !$conn->query("SELECT COUNT(*) FROM lms_policy_acceptances WHERE course_id = $cid")->fetchColumn());
    $acc = lmsPolicyAccept($conn, $A, $cid, 1, '127.0.0.1', 'ZZ agent');
    ok('accepting version 1 is recorded, and it counts', $acc['article_version'] === 1 && $acc['counts'] === true);
    $row = $conn->query("SELECT * FROM lms_policy_acceptances WHERE course_id = $cid")->fetch(PDO::FETCH_ASSOC);
    ok('the record keeps the person, the version, the title, the address', $row && (int)$row['learner_id'] === $nonManager
        && $row['article_title'] === 'ZZ Acceptable Use Policy' && $row['ip_address'] === '127.0.0.1' && $row['learner_name'] !== '');
    ok('their progress is completed, so My Courses and the reminders see it as done',
        $conn->query("SELECT status FROM lms_progress WHERE learner_type = 'analyst' AND learner_id = $nonManager AND course_id = $cid")->fetchColumn() === 'completed');
    ok('the report: they accepted, the other has not', $state() === [$admin => 'outstanding', $nonManager => 'accepted'], json_encode($state()));

    echo "\nA new version\n";
    $conn->prepare("UPDATE knowledge_articles SET version = 2 WHERE id = ?")->execute([$ok]);
    ok('a minor change (the article moves to version 2, nothing else): the acceptance still stands - the TRAP',
        $state()[$nonManager] === 'accepted' && lmsPolicyLatestAcceptance($conn, lmsPolicyCourse($conn, $cid), $A)['counts'] === true);
    ok('...and accepting the old version now is refused (it is not on anyone\'s screen)', refused(fn() => lmsPolicyAccept($conn, $A, $cid, 1, null, null)) === t('lms.policy.err_changed'));
    $reset = lmsPolicyRequireAgain($conn, $cid, $admin, 7);
    $c = lmsPolicyCourse($conn, $cid);
    ok('everyone must accept again: version 2 is in force and the one person who had accepted is reset', (int)$c['policy_version'] === 2 && $reset === 1);
    ok('their state is now "must accept again", and progress is not started', $state()[$nonManager] === 'again'
        && $conn->query("SELECT status FROM lms_progress WHERE learner_type = 'analyst' AND learner_id = $nonManager AND course_id = $cid")->fetchColumn() === 'not_started');
    ok('the deadline moved to 7 days from today', substr((string)$conn->query("SELECT deadline FROM lms_course_assignments WHERE course_id = $cid")->fetchColumn(), 0, 10) === date('Y-m-d', strtotime('+7 days')));
    ok('the old acceptance is still on the record, against version 1',
        (int)$conn->query("SELECT article_version FROM lms_policy_acceptances WHERE course_id = $cid")->fetchColumn() === 1);
    ok('it was logged', (bool)$conn->query("SELECT COUNT(*) FROM system_logs WHERE id > $t0 AND log_type = 'lms_policy_reaccept' AND details LIKE '%\"course_id\":$cid,%'")->fetchColumn());
    lmsPolicyAccept($conn, $A, $cid, 2, null, null);
    ok('accepting version 2: accepted again, two rows on the record', $state()[$nonManager] === 'accepted'
        && count(lmsPolicyHistory($conn, $cid)) === 2 && (int)lmsPolicyHistory($conn, $cid)[0]['article_version'] === 2);

    echo "\nOverdue, and who may ask again\n";
    $conn->prepare("UPDATE lms_course_assignments SET deadline = DATE_SUB(CURDATE(), INTERVAL 2 DAY) WHERE course_id = ?")->execute([$cid]);
    ok('past the deadline: the one who has not accepted is overdue, the one who has is not', $state() === [$admin => 'overdue', $nonManager => 'accepted'], json_encode($state()));
    ok('the report puts overdue first', lmsPolicyReport($conn, $cid)[0]['state'] === 'overdue');
    ok('an LMS manager may ask everyone again', lmsPolicyMayRequireAgain($conn, $admin, $c));
    ok('someone who is neither a manager nor the owner may not', !lmsPolicyMayRequireAgain($conn, $nonManager, $c));
    $conn->prepare("UPDATE knowledge_articles SET owner_id = ? WHERE id = ?")->execute([$nonManager, $ok]);
    ok('...but the article\'s owner may (the control)', lmsPolicyMayRequireAgain($conn, $nonManager, lmsPolicyCourse($conn, $cid)));
    ok("Knowledge sees the article is a policy", array_column(lmsPolicyCoursesForArticle($conn, $ok), 'id') === [$cid] && lmsPolicyCoursesForArticle($conn, $rest) === []);
    $conn->prepare("UPDATE knowledge_articles SET is_published = 0 WHERE id = ?")->execute([$ok]);
    ok('an article that goes back to draft cannot be accepted', refused(fn() => lmsPolicyAccept($conn, $A, $cid, 2, null, null)) === t('lms.policy.err_unavailable')
        && lmsPolicyArticleProblem(lmsPolicyCourse($conn, $cid)) === 'draft');
    $conn->prepare("UPDATE knowledge_articles SET is_published = 1 WHERE id = ?")->execute([$ok]);

    // ── The API, as an administrator, over HTTP ────────────────────────────
    if ($url) {
        echo "\nThe API (as an administrator)\n";
        $sid = 'zzpolicy' . bin2hex(random_bytes(8));
        $sessFile = rtrim($sessDir, '/') . '/sess_' . $sid;
        $csrf = bin2hex(random_bytes(32));
        file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';analyst_name|s:7:"ZZ Test";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $http = function (string $method, string $path, ?array $body = null) use ($url, $sid, $csrf): array {
            $ch = curl_init($url . '/' . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sid,
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf, 'Origin: ' . preg_replace('#^(https?://[^/]+).*$#', '$1', $url)]]);
            if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            $raw = (string)curl_exec($ch);
            $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            curl_close($ch);
            return [substr($raw, 0, $hs), substr($raw, $hs)];
        };
        [, $b] = $http('GET', "api/lms/policy.php?course_id=$cid");
        $d = json_decode($b, true) ?: [];
        ok('the learner view: the article, version 2, nothing accepted yet', ($d['article']['version'] ?? 0) === 2 && $d['mine'] === null && str_contains($d['article']['body'] ?? '', 'must'), substr($b, 0, 300));
        [, $b] = $http('POST', 'api/lms/policy.php', ['action' => 'accept', 'course_id' => $cid, 'version' => 1]);
        ok('accepting a version that is not on screen is refused', (json_decode($b, true)['success'] ?? true) === false && str_contains($b, 'changed'), $b);
        [, $b] = $http('POST', 'api/lms/policy.php', ['action' => 'accept', 'course_id' => $cid, 'version' => 2]);
        ok('accepting version 2 works', (json_decode($b, true)['acceptance']['counts'] ?? false) === true, $b);
        [, $b] = $http('GET', "api/lms/policy.php?course_id=$cid&view=report");
        $d = json_decode($b, true) ?: [];
        ok('the report: both accepted now', ($d['counts']['accepted'] ?? 0) === 2 && count($d['history'] ?? []) === 3, substr($b, 0, 300));
        [$h, $b] = $http('GET', "api/lms/policy.php?course_id=$cid&view=csv");
        ok('the CSV downloads with a header row', str_contains($h, 'text/csv') && str_contains($b, 'Version accepted'), substr($h, 0, 200));
        [, $b] = $http('GET', "api/lms/policy.php?article_id=$ok");
        ok('Knowledge\'s question: this article is a policy, and the admin may ask everyone again', (json_decode($b, true)['policies'][0]['may_require_again'] ?? false) === true, $b);

        // The portal: everyone on it is assigned; a portal user opens it and accepts as THEMSELVES.
        echo "\nThe portal\n";
        $portalUser = 0;
        foreach ($conn->query("SELECT id FROM users WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN) as $u) {
            if (requesterIsActive($conn, (int)$u)) { $portalUser = (int)$u; break; }
        }
        if ($portalUser) {
            $conn->prepare("INSERT INTO lms_course_assignments (course_id, target_type, group_id, deadline, assigned_by_id, created_datetime) VALUES (?, 'all_users', 0, DATE_ADD(CURDATE(), INTERVAL 10 DAY), ?, UTC_TIMESTAMP())")->execute([$cid, $admin]);
            file_put_contents($sessFile, 'ss_user_id|i:' . $portalUser . ';ss_user_name|s:7:"ZZ User";csrf_token|s:64:"' . $csrf . '";');
            [$h, $b] = $http('GET', "self-service/course.php?id=$cid");
            ok('the portal page is the policy player', str_contains($b, 'id="policyStage"') && str_contains($b, 'lms-policy-player.js') && str_contains($b, 'safe-html.js'), strtok($h, "\n") . ' ' . (preg_match('/^Location: .*$/mi', $h, $m) ? $m[0] : '') . ' ' . substr(strip_tags($b), 0, 200));

            // The article is for analysts only (Knowledge's default audience): not for the portal.
            [, $b] = $http('GET', "api/lms/policy.php?as=portal&course_id=$cid");
            $d = json_decode($b, true) ?: [];
            ok('an analysts-only article: the portal user is not shown its text', ($d['problem'] ?? '') === 'internal' && array_key_exists('article', $d) && $d['article'] === null, substr($b, 0, 200));
            [, $b] = $http('POST', 'api/lms/policy.php?as=portal', ['action' => 'accept', 'course_id' => $cid, 'version' => 2]);
            ok('...and cannot accept it', (json_decode($b, true)['success'] ?? true) === false, $b);
            $rep = lmsPolicyCourse($conn, $cid);
            ok('...and the manager is warned (portal people are assigned an analysts-only article)', !lmsPolicyPortalCanRead($rep));

            // Its audience now includes the portal (the control): shown, and accepted.
            $conn->prepare("UPDATE knowledge_articles SET audience = ? WHERE id = ?")->execute([Audience::visibleTo(Audience::CUSTOMER)[0], $ok]);
            [, $b] = $http('GET', "api/lms/policy.php?as=portal&course_id=$cid");
            ok('with the portal in its audience, the portal user is shown it', (json_decode($b, true)['article']['version'] ?? 0) === 2, substr($b, 0, 200));
            [, $b] = $http('POST', 'api/lms/policy.php?as=portal', ['action' => 'accept', 'course_id' => $cid, 'version' => 2]);
            ok('a portal user accepts, recorded as a portal user', (json_decode($b, true)['success'] ?? false) === true
                && (int)$conn->query("SELECT COUNT(*) FROM lms_policy_acceptances WHERE course_id = $cid AND learner_type = 'user' AND learner_id = $portalUser")->fetchColumn() === 1, $b);
            [, $b] = $http('GET', "api/lms/policy.php?course_id=$cid&view=report");
            ok('...who cannot read the report (managers only)', (json_decode($b, true)['success'] ?? true) === false, substr($b, 0, 200));
        } else {
            echo "  SKIP  no active portal user on this install\n";
        }
    } else {
        echo "  SKIP  HTTP checks (pass the install URL as the first argument)\n";
    }
} finally {
    if ($sessFile) @unlink($sessFile);
    foreach ($courses as $cid) {
        $conn->prepare("DELETE FROM lms_policy_acceptances WHERE course_id = ?")->execute([$cid]);   // test rows only - the app never deletes these
        $conn->prepare("DELETE FROM lms_progress WHERE course_id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM lms_course_assignments WHERE course_id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM lms_reminders_sent WHERE course_id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM lms_courses WHERE id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM system_logs WHERE log_type = 'lms_policy_reaccept' AND id > ? AND details LIKE ?")->execute([$t0, '%"course_id":' . $cid . ',%']);
    }
    if ($group) {
        $conn->prepare("DELETE FROM lms_learning_group_members WHERE group_id = ?")->execute([$group]);
        $conn->prepare("DELETE FROM lms_learning_groups WHERE id = ?")->execute([$group]);
    }
    foreach ($art as $a) $conn->prepare("DELETE FROM knowledge_articles WHERE id = ?")->execute([$a]);
    echo "  cleanup: removed " . count($art) . " ZZ articles, " . count($courses) . " policy, the ZZ group\n";
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
