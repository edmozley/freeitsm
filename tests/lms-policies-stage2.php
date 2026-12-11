<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Policies, stage 2 (Policies-Design): rules, new joiners, managers, the Report Pack block,
 * Watchtower, training_due and "What changed?".
 *
 * ZZ fixtures - a company, a location, portal users with a department / company / location and a
 * manager, an analyst, an article and a policy - all removed afterwards, including on failure.
 *
 *   - RULES: a department rule reaches analysts and portal users whatever the case and spacing,
 *     not another department (control); a company and a location rule reach their portal users;
 *     somebody who MOVES department drops one and picks up the other; both reach functions agree
 *     (the manager's list and the learner's own access); two departments on one course is allowed
 *   - JOINERS: an assignment's first look seeds everyone already there (no deadline of their own -
 *     the upgrade TRAP); somebody reached later gets today + joiner_days, never earlier than the
 *     assignment's deadline; with joiner_days off they get the assignment's deadline (control)
 *   - MANAGERS: one notice per manager per course, the overdue people listed, a portal user's
 *     manager and an analyst's (through the portal user with the same email); sent again only
 *     when the list changes
 *   - the Report Pack block, Watchtower's count (managers only), training_due, and "What
 *     changed?" - the paragraphs taken out and put in worked out in code, and ONLY those sent to
 *     the AI (the stand-in AI server, tests/ai-compatible/mock.php)
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/lms-policies-stage2.php
 *
 * @wiki Policies-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/rbac.php';
require_once 'includes/lms/policies.php';
require_once 'includes/lms_reminders.php';
require_once 'includes/report_packs/blocks.php';
require_once 'includes/watchtower_queries.php';
require_once 'includes/ai_settings.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- " . substr($detail, 0, 400) : '') . "\n"; }
}

echo "\nPolicies, stage 2\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
}
if (!lmsRulesAvailable($conn) || !lmsJoinersAvailable($conn)) exit("Run Database Verification first.\n");
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();

$made = ['users' => [], 'analysts' => [], 'tenants' => [], 'asset_locations' => [], 'knowledge_articles' => [], 'courses' => [], 'groups' => []];
$tag = 'zz' . bin2hex(random_bytes(3));
$LOG = __DIR__ . '/ai-compatible/last-request.json';
$server = null; $savedAi = [];
try {
    // ── Fixtures ────────────────────────────────────────────────────────
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["ZZ Co $tag"]);
    $co = $made['tenants'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO asset_locations (name) VALUES (?)")->execute(["ZZ Site $tag"]);
    $loc = $made['asset_locations'][] = (int)$conn->lastInsertId();
    $user = function (string $name, array $extra = []) use ($conn, $tag, &$made): int {
        $cols = array_merge(['email' => "$name.$tag@example.invalid", 'username' => "$name.$tag", 'display_name' => "ZZ $name", 'is_active' => 1], $extra);
        $conn->prepare("INSERT INTO users (" . implode(',', array_keys($cols)) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")->execute(array_values($cols));
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $boss   = $user('boss');
    $fin    = $user('finance', ['department' => 'ZZ Finance ' . $tag, 'manager_id' => $boss]);
    $fin2   = $user('finance2', ['department' => '  zz finance ' . strtoupper($tag) . ' ']);   // other case, spaces
    $sales  = $user('sales', ['department' => 'ZZ Sales ' . $tag]);
    $coUser = $user('company', ['tenant_id' => $co]);
    $locUser = $user('located', ['location_id' => $loc]);
    // An analyst in Finance, who is also a portal user (same email) with a manager.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, department) VALUES (?, 'x', ?, ?, 1, ?)")
         ->execute(["an.$tag", 'ZZ Analyst', "an.$tag@example.invalid", 'zz FINANCE ' . $tag]);
    $an = $made['analysts'][] = (int)$conn->lastInsertId();
    $user('an', ['email' => "an.$tag@example.invalid", 'manager_id' => $boss]);

    $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, owner_id, is_published, version, audience, created_datetime, modified_datetime)
                    VALUES (?, ?, ?, ?, 1, 2, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute(["ZZ Policy $tag", '<p>Rule one stays.</p><p>Passwords: twelve characters.</p><p>Report lost devices.</p>', $admin, $admin, Audience::visibleTo(Audience::CUSTOMER)[0]]);
    $art = $made['knowledge_articles'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO knowledge_article_versions (article_id, version, title, body, saved_by_id, saved_datetime) VALUES (?, 1, ?, ?, ?, UTC_TIMESTAMP())")
         ->execute([$art, "ZZ Policy $tag", '<p>Rule one stays.</p><p>Passwords: eight characters.</p>', $admin]);
    $cid = $made['courses'][] = lmsPolicyCreate($conn, $art, '', '', $admin);

    $assign = function (string $type, int $group, ?string $value, ?string $deadline, ?int $joinerDays) use ($conn, $cid, $admin): int {
        $conn->prepare("INSERT INTO lms_course_assignments (course_id, target_type, group_id, deadline, assigned_by_id, target_value, joiner_days, created_datetime)
                        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$cid, $type, $group, $deadline, $admin, $value, $joinerDays]);
        $id = (int)$conn->lastInsertId();
        lmsJoinersRecord($conn, $id);   // as assignments.php does when one is made
        return $id;
    };
    $reached = function () use ($conn, $cid): array {
        $o = [];
        foreach (lmsPolicyReport($conn, $cid) as $r) $o[$r['learner_type'] . ':' . $r['learner_id']] = $r;
        return $o;
    };

    // ── Rules ───────────────────────────────────────────────────────────
    echo "\nRules\n";
    $fdept = 'ZZ Finance ' . $tag;
    ok('a department rule is valid with its own key, refused with another', lmsAssignmentTargetProblem($conn, 'department', lmsDepartmentKey($fdept), $fdept) === null
        && lmsAssignmentTargetProblem($conn, 'department', 12345, $fdept) !== null);
    ok('a company or location that does not exist is refused', lmsAssignmentTargetProblem($conn, 'company', 999999999) !== null && lmsAssignmentTargetProblem($conn, 'location', 999999999) !== null);
    $aDept = $assign('department', lmsDepartmentKey($fdept), $fdept, date('Y-m-d', strtotime('+20 days')), null);
    $r = $reached();
    ok('Finance reaches both portal users whatever the case and spacing, and the Finance analyst', isset($r["user:$fin"], $r["user:$fin2"], $r["analyst:$an"]), json_encode(array_keys($r)));
    ok('...and not Sales (the control)', !isset($r["user:$sales"]));
    ok('the learner\'s own side agrees (they can open it)', lmsCanAccessCourse($conn, LmsLearner::user($fin2), $cid) && lmsCanAccessCourse($conn, LmsLearner::analyst($an), $cid)
        && !lmsCanAccessCourse($conn, LmsLearner::user($sales), $cid));
    $conn->prepare("INSERT INTO lms_course_assignments (course_id, target_type, group_id, deadline, assigned_by_id, target_value) VALUES (?, 'department', ?, NULL, ?, ?)")
         ->execute([$cid, lmsDepartmentKey('ZZ Sales ' . $tag), $admin, 'ZZ Sales ' . $tag]);
    ok('a second department on the same course is allowed (the key TRAP)', isset($reached()["user:$sales"]));
    $conn->prepare("DELETE FROM lms_course_assignments WHERE course_id = ? AND target_type = 'department' AND target_value = ?")->execute([$cid, 'ZZ Sales ' . $tag]);
    $conn->prepare("UPDATE users SET department = ? WHERE id = ?")->execute(['ZZ Sales ' . $tag, $fin2]);
    ok('somebody who moves to Sales drops the Finance policy', !isset($reached()["user:$fin2"]) && !lmsCanAccessCourse($conn, LmsLearner::user($fin2), $cid));
    $conn->prepare("UPDATE users SET department = ? WHERE id = ?")->execute([$fdept, $fin2]);
    $assign('company', $co, null, null, null);
    $assign('location', $loc, null, null, null);
    $r = $reached();
    ok('a company rule and a location rule reach their portal users', isset($r["user:$coUser"], $r["user:$locUser"]));

    // ── Joiners ─────────────────────────────────────────────────────────
    echo "\nNew joiners\n";
    $past = date('Y-m-d', strtotime('-3 days'));
    $conn->prepare("UPDATE lms_course_assignments SET deadline = ?, joiner_days = 14 WHERE id = ?")->execute([$past, $aDept]);
    lmsJoinersRecord($conn, null, $cid);
    $r = $reached();
    ok('the people there from the start keep the assignment\'s deadline (now past: overdue)', substr((string)$r["user:$fin"]['deadline'], 0, 10) === $past && $r["user:$fin"]['state'] === 'overdue');
    $late = $user('late', ['department' => $fdept]);
    lmsJoinersRecord($conn, null, $cid);
    $r = $reached();
    ok('somebody who joins Finance later gets 14 days from today, so is not overdue', substr((string)$r["user:$late"]['deadline'], 0, 10) === date('Y-m-d', strtotime('+14 days')) && $r["user:$late"]['state'] === 'outstanding', json_encode($r["user:$late"] ?? null));
    ok('...and sees the same deadline in their own course list', substr((string)(array_values(array_filter(lmsMyCourses($conn, LmsLearner::user($late)), fn($c) => (int)$c['id'] === $cid))[0]['deadline'] ?? ''), 0, 10) === date('Y-m-d', strtotime('+14 days')));
    $conn->prepare("UPDATE lms_course_assignments SET joiner_days = NULL WHERE id = ?")->execute([$aDept]);
    $late2 = $user('late2', ['department' => $fdept]);
    lmsJoinersRecord($conn, null, $cid);
    ok('with joiner days off, a later joiner gets the assignment\'s deadline (the control)', substr((string)$reached()["user:$late2"]['deadline'], 0, 10) === $past);
    $conn->prepare("UPDATE lms_course_assignments SET joiner_days = 14 WHERE id = ?")->execute([$aDept]);
    $seeded = $conn->query("SELECT learner_type, learner_id, deadline FROM lms_assignment_reached WHERE assignment_id = $aDept")->fetchAll(PDO::FETCH_ASSOC);
    $byKey = []; foreach ($seeded as $s) $byKey[$s['learner_type'] . ':' . $s['learner_id']] = $s['deadline'];
    ok('the people there from the start were recorded with no deadline of their own; the joiner with one',
        array_key_exists("user:$fin", $byKey) && $byKey["user:$fin"] === null && array_key_exists("analyst:$an", $byKey) && $byKey["analyst:$an"] === null
        && !empty($byKey["user:$late"]), json_encode($byKey));

    // ── Managers ────────────────────────────────────────────────────────
    echo "\nTelling managers\n";
    $notices = array_values(array_filter(lmsManagerNoticesDue($conn, 2), fn($n) => $n['course_id'] === $cid));
    $names = $notices ? array_column($notices[0]['people'], 'name') : [];
    ok('one notice to the manager for this policy', count($notices) === 1 && $notices[0]['manager_id'] === $boss, json_encode($notices));
    ok('...listing the overdue portal user and the analyst (through the portal user with the same email)', in_array('ZZ finance', $names, true) && in_array('ZZ Analyst', $names, true), json_encode($names));
    ok('...not the person who joined late (not overdue), nor anyone without a manager', !in_array('ZZ late', $names, true) && !in_array('ZZ finance2', $names, true));
    ok('nobody is told before they are that many days overdue (the control)', !array_filter(lmsManagerNoticesDue($conn, 30), fn($n) => $n['course_id'] === $cid));
    $fp = $notices[0]['fingerprint'];
    $conn->prepare("INSERT INTO lms_reminders_sent (learner_type, learner_id, course_id, reminder_kind, fingerprint, sent_datetime) VALUES ('manager', ?, ?, 'manager', ?, UTC_TIMESTAMP())")->execute([$boss, $cid, $fp]);
    ok('once sent, the same list is not sent again', array_values(array_filter(lmsManagerNoticesDue($conn, 2), fn($n) => $n['course_id'] === $cid))[0]['already_sent'] === true);
    $conn->prepare("UPDATE users SET manager_id = ? WHERE id = ?")->execute([$boss, $fin2]);
    $n2 = array_values(array_filter(lmsManagerNoticesDue($conn, 2), fn($n) => $n['course_id'] === $cid))[0];
    ok('when the list changes, it goes again', $n2['fingerprint'] !== $fp && $n2['already_sent'] === false);
    $msg = lmsManagerNoticeMessage($n2);
    ok('the message names the policy and the people, escaped', str_contains($msg['subject'], "ZZ Policy $tag") && str_contains($msg['body'], 'ZZ finance2'));

    // ── Report Pack, Watchtower, training_due ───────────────────────────
    echo "\nEverywhere else\n";
    $blk = rpBlockData($conn, $admin, 'lms.policies', ['show' => 'summary'], []);
    $row = array_values(array_filter($blk['rows'], fn($x) => $x['policy'] === "ZZ Policy $tag"))[0] ?? null;
    $counts = array_count_values(array_column(lmsPolicyReport($conn, $cid), 'state'));
    ok('the Report Pack block: the same counts as the policy\'s page', $row && $row['overdue'] === (string)($counts['overdue'] ?? 0) && $row['outstanding'] === (string)($counts['outstanding'] ?? 0), json_encode([$row, $counts]));
    $blk = rpBlockData($conn, $admin, 'lms.policies', ['show' => 'people'], []);
    ok('...and who has not accepted, by name', (bool)array_filter($blk['rows'], fn($x) => $x['person'] === 'ZZ finance'));
    $wt = getWatchtowerData($conn, $admin);
    ok('Watchtower counts the overdue for an LMS manager', ($wt['knowledge']['policy_overdue'] ?? 0) >= ($counts['overdue'] ?? 0) && ($counts['overdue'] ?? 0) > 0, json_encode($wt['knowledge']['policy_overdue'] ?? null));
    $nonManager = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id LIMIT 1")->fetchColumn();
    if ($nonManager && !lmsCanManage($conn, $nonManager)) {
        ok('...and shows nothing to somebody who does not manage the LMS', getWatchtowerData($conn, $nonManager)['knowledge']['policy_overdue'] === null);
    }
    $due = array_filter(lmsMyCourses($conn, LmsLearner::user($fin)), fn($c) => (int)$c['id'] === $cid && $c['is_overdue']);
    ok('training_due\'s source (My Courses) lists the overdue policy', (bool)$due);

    // ── What changed? ───────────────────────────────────────────────────
    echo "\nWhat changed?\n";
    $d = lmsPolicyDiff(lmsPolicyParagraphs('<p>Rule one stays.</p><p>Passwords: eight characters.</p>'),
                       lmsPolicyParagraphs('<p>Rule one stays.</p><p>Passwords: twelve characters.</p><p>Report lost devices.</p>'));
    ok('the difference is worked out in code: one paragraph out, two in, the unchanged one in neither',
        $d['removed'] === ['Passwords: eight characters.'] && $d['added'] === ['Passwords: twelve characters.', 'Report lost devices.'], json_encode($d));
    $conn->prepare("INSERT INTO lms_policy_acceptances (course_id, article_id, article_version, article_title, learner_type, learner_id, learner_name, accepted_datetime)
                    VALUES (?, ?, 1, 'x', 'user', ?, 'ZZ', UTC_TIMESTAMP())")->execute([$cid, $art, $fin]);
    $conn->prepare("UPDATE lms_courses SET policy_version = 2 WHERE id = ?")->execute([$cid]);
    foreach (aiSettingsKeys('lms_ai') as $k) {
        $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $s->execute([$k]);
        $v = $s->fetchColumn(); $savedAi[$k] = $v === false ? null : $v;
    }
    $port = 19960 + random_int(0, 30);
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'], [1 => ['file', sys_get_temp_dir() . "/zzpol-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/zzpol-$port.err", 'w']], $pipes, getcwd());
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    aiSettingsSave($conn, 'lms_ai', ['provider' => 'openai_compatible', 'model' => 'script', 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
    ok('"What changed?" is offered once LMS AI is set up', lmsPolicyWhatChangedReady($conn));
    @unlink($LOG);
    $answer = lmsPolicyWhatChanged($conn, lmsPolicyCourse($conn, $cid), LmsLearner::user($fin));
    $sent = json_encode(is_file($LOG) ? json_decode((string)file_get_contents($LOG), true) : [], JSON_UNESCAPED_UNICODE);
    ok('an answer came back', $answer !== '');
    ok('the AI was sent what was taken out and put in', str_contains($sent, 'eight characters') && str_contains($sent, 'twelve characters') && str_contains($sent, 'Report lost devices'));
    ok('...and not the paragraph that did not change', !str_contains($sent, 'Rule one stays'));
    $refused = null;
    try { lmsPolicyWhatChanged($conn, lmsPolicyCourse($conn, $cid), LmsLearner::user($sales)); } catch (InvalidArgumentException $e) { $refused = $e->getMessage(); }
    ok('somebody with no older acceptance gets nothing to compare', $refused === t('lms.policy.err_nothing_changed'));
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    @unlink($LOG);
    foreach ($savedAi as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
    }
    foreach ($made['courses'] as $c) {
        foreach ($conn->query("SELECT id FROM lms_course_assignments WHERE course_id = " . (int)$c)->fetchAll(PDO::FETCH_COLUMN) as $aid) lmsJoinersForget($conn, (int)$aid);
        foreach (['lms_policy_acceptances', 'lms_progress', 'lms_course_assignments', 'lms_reminders_sent'] as $t) $conn->prepare("DELETE FROM $t WHERE course_id = ?")->execute([$c]);
        $conn->prepare("DELETE FROM lms_courses WHERE id = ?")->execute([$c]);
    }
    foreach ($made['knowledge_articles'] as $a) {
        $conn->prepare("DELETE FROM knowledge_article_versions WHERE article_id = ?")->execute([$a]);
        $conn->prepare("DELETE FROM knowledge_articles WHERE id = ?")->execute([$a]);
    }
    foreach ($made['users'] as $u) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$u]);
    foreach ($made['analysts'] as $a) $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$a]);
    foreach ($made['tenants'] as $t) $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$t]);
    foreach ($made['asset_locations'] as $l) $conn->prepare("DELETE FROM asset_locations WHERE id = ?")->execute([$l]);
    echo "  cleanup: removed the ZZ people, company, location, article and policy\n";
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
