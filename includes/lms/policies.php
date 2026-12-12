<?php
/**
 * Policies: a kind of LMS course that IS a Knowledge article, and the record of who accepted
 * which version of it (Policies-Design, stage 1 - 11 December 2026).
 *
 *   lms_courses.content_type = 'policy'
 *   lms_courses.policy_article_id   the article - the policy's only text, written, versioned and
 *                                   reviewed in Knowledge; the course never holds a copy
 *   lms_courses.policy_version      the LOWEST article version whose acceptance still counts.
 *                                   A minor change leaves it alone; "everyone must accept
 *                                   again" raises it to the article's current version.
 *   lms_policy_acceptances          every acceptance, append-only (who, which version, when, from
 *                                   where) - the evidence an auditor asks for
 *
 * An acceptance also marks the person's lms_progress row 'completed', so My Courses, the portal,
 * the Progress tab, the reminders and training_due all see a policy exactly as a course - none
 * of them needed changing. Asking everyone again puts those rows back to 'not_started' and gives
 * the assignments a new deadline; the reminder log's fingerprint includes the due date, so the
 * reminders start again by themselves.
 *
 * TRAP: an acceptance counts while its version is at least policy_version - never compare with
 * the article's CURRENT version. A minor change moves the article on and must not make everyone
 * overdue.
 *
 * @wiki Policies-Developer-Guide
 */

require_once __DIR__ . '/../lms_access.php';
require_once __DIR__ . '/knowledge_source.php';   // lmsSharedOnlySql()
require_once __DIR__ . '/../knowledge/audience.php';   // Audience::visibleTo()

/** Days people get to accept again after "everyone must accept again", when nobody says. */
const LMS_POLICY_REACCEPT_DAYS = 14;

/**
 * A policy course with its article: [course row + article_title, article_body, article_version,
 * article_published, article_archived], or null when the course is not an active policy.
 * The article fields are null when the article no longer exists.
 */
function lmsPolicyCourse(PDO $conn, int $courseId): ?array
{
    $st = $conn->prepare(
        "SELECT c.*, a.title AS article_title, a.body AS article_body, a.version AS article_version,
                a.is_published AS article_published, a.is_archived AS article_archived, a.owner_id AS article_owner_id,
                a.audience AS article_audience
           FROM lms_courses c
      LEFT JOIN knowledge_articles a ON a.id = c.policy_article_id
          WHERE c.id = ? AND c.is_active = 1 AND c.content_type = 'policy'");
    $st->execute([$courseId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Whether the policy's article can be read and accepted now: it exists, is published and is not
 * in the recycle bin - and, for a portal learner, its audience includes people on the portal.
 * Returns null when it can, or a reason ('missing', 'draft', 'archived', 'internal').
 *
 * TRAP: the audience check is per LEARNER. An analysts-only article is a perfectly good policy for
 * staff; assigned to "everyone on the portal" it must still not be shown to them - the same leak
 * as an access list, through the audience instead (lmsPolicyEligibleSql() cannot catch it, as the
 * audience can change after the policy is made). The policy's page warns the manager.
 */
function lmsPolicyArticleProblem(array $course, ?LmsLearner $learner = null): ?string
{
    if ($course['article_title'] === null) return 'missing';
    if ((int)$course['article_archived'] === 1) return 'archived';
    if ((int)$course['article_published'] !== 1) return 'draft';
    if ($learner && !$learner->isAnalyst() && !lmsPolicyPortalCanRead($course)) return 'internal';
    return null;
}

/** Whether the policy's article is for people on the portal too (its Knowledge audience). */
function lmsPolicyPortalCanRead(array $course): bool
{
    return in_array((string)($course['article_audience'] ?? ''), Audience::visibleTo(Audience::CUSTOMER), true);
}

/**
 * SQL narrowing knowledge_articles to the ones that may become a policy.
 *
 * TRAP: making an article a policy SHOWS it to everyone it is assigned to - the player reads it
 * for them whatever Knowledge's own permissions say, as a course's lessons are shown. So only
 * an article meant for everyone qualifies: shared across companies (the LMS rule,
 * lmsSharedOnlySql()) and not on an access list. Widen this and a restricted document can be
 * handed to all staff by assigning it.
 */
function lmsPolicyEligibleSql(PDO $conn): string
{
    return lmsSharedOnlySql($conn)
        . (tenancyColumnExists($conn, 'knowledge_articles', 'is_restricted') ? ' AND COALESCE(is_restricted, 0) = 0' : '');
}

/**
 * Whether an article may become a policy: it exists, is published, not archived and meant for
 * everyone (lmsPolicyEligibleSql()). Returns the article [id, title, version] or throws
 * InvalidArgumentException with a reason a person can act on.
 */
function lmsPolicyArticleForNew(PDO $conn, int $articleId): array
{
    $ok = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles WHERE id = ?" . lmsPolicyEligibleSql($conn));
    $ok->execute([$articleId]);
    if (!(int)$ok->fetchColumn()) {
        $exists = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles WHERE id = ?");
        $exists->execute([$articleId]);
        if ((int)$exists->fetchColumn()) throw new InvalidArgumentException(t('lms.policy.err_restricted'));
    }
    $st = $conn->prepare("SELECT id, title, version, is_published, is_archived FROM knowledge_articles WHERE id = ?");
    $st->execute([$articleId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) throw new InvalidArgumentException(t('lms.policy.err_no_article'));
    if ((int)$a['is_archived'] === 1) throw new InvalidArgumentException(t('lms.policy.err_archived'));
    if ((int)$a['is_published'] !== 1) throw new InvalidArgumentException(t('lms.policy.err_draft'));
    return ['id' => (int)$a['id'], 'title' => (string)$a['title'], 'version' => max(1, (int)$a['version'])];
}

/**
 * Make a policy course for an article. The version in force is the article's version now.
 *
 * @return int the new lms_courses id
 */
function lmsPolicyCreate(PDO $conn, int $articleId, string $title, string $description, int $byAnalystId): int
{
    $a = lmsPolicyArticleForNew($conn, $articleId);
    $title = trim($title) !== '' ? trim($title) : $a['title'];
    $conn->prepare("INSERT INTO lms_courses (title, description, content_type, policy_article_id, policy_version,
                                             created_by_id, created_datetime, updated_datetime)
                    VALUES (?, ?, 'policy', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute([mb_substr($title, 0, 255), $description, $a['id'], $a['version'], $byAnalystId]);
    return (int)$conn->lastInsertId();
}

/** The learner's name as it should be kept on the acceptance record. */
function lmsPolicyLearnerName(PDO $conn, LmsLearner $learner): string
{
    if ($learner->isAnalyst()) {
        $st = $conn->prepare("SELECT full_name FROM analysts WHERE id = ?");
    } else {
        $st = $conn->prepare("SELECT COALESCE(NULLIF(display_name, ''), email, username) FROM users WHERE id = ?");
    }
    $st->execute([$learner->id()]);
    return (string)($st->fetchColumn() ?: '');
}

/**
 * The learner's latest acceptance of this policy: [article_version, accepted_datetime, counts]
 * - counts is whether it still stands (its version is at least policy_version) - or null.
 */
function lmsPolicyLatestAcceptance(PDO $conn, array $course, LmsLearner $learner): ?array
{
    $st = $conn->prepare("SELECT article_version, accepted_datetime FROM lms_policy_acceptances
                           WHERE course_id = ? AND learner_type = ? AND learner_id = ?
                           ORDER BY accepted_datetime DESC, id DESC LIMIT 1");
    $st->execute([(int)$course['id'], $learner->type(), $learner->id()]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    return [
        'article_version'   => (int)$r['article_version'],
        'accepted_datetime' => $r['accepted_datetime'],
        'counts'            => (int)$r['article_version'] >= (int)$course['policy_version'],
    ];
}

/**
 * Accept a policy. $seenVersion is the article version that was on the person's screen: if the
 * article has moved on since, nothing is recorded and they are asked to read it again - accepting
 * text you have not seen is the one thing this record must never say.
 *
 * Writes the acceptance (append-only) and marks the person's progress completed, in one
 * transaction. Returns the acceptance as lmsPolicyLatestAcceptance() gives it.
 *
 * @throws InvalidArgumentException  with a message for the person: not a policy, not readable,
 *                                    or changed since they opened it
 */
function lmsPolicyAccept(PDO $conn, LmsLearner $learner, int $courseId, int $seenVersion, ?string $ip, ?string $userAgent): array
{
    $course = lmsPolicyCourse($conn, $courseId);
    if (!$course) throw new InvalidArgumentException(t('lms.policy.err_not_policy'));
    if (lmsPolicyArticleProblem($course, $learner) !== null) throw new InvalidArgumentException(t('lms.policy.err_unavailable'));
    if ($seenVersion !== (int)$course['article_version']) throw new InvalidArgumentException(t('lms.policy.err_changed'));

    $conn->beginTransaction();
    try {
        $conn->prepare("INSERT INTO lms_policy_acceptances
                            (course_id, article_id, article_version, article_title, learner_type, learner_id,
                             learner_name, accepted_datetime, ip_address, user_agent)
                        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?)")
             ->execute([$courseId, (int)$course['policy_article_id'], $seenVersion, mb_substr((string)$course['article_title'], 0, 255),
                        $learner->type(), $learner->id(), mb_substr(lmsPolicyLearnerName($conn, $learner), 0, 255),
                        $ip !== null ? mb_substr($ip, 0, 45) : null, $userAgent !== null ? mb_substr($userAgent, 0, 255) : null]);
        $p = lmsProgressRowFor($conn, $learner, $courseId);
        // Not COALESCE(completion_datetime, ...) as the course grader does: accepting again after
        // a new version is a new completion, and its date is the one that matters.
        $conn->prepare("UPDATE lms_progress SET status = 'completed', completion_datetime = UTC_TIMESTAMP(),
                               attempt_count = attempt_count + 1, last_access = UTC_TIMESTAMP(), updated_datetime = UTC_TIMESTAMP()
                         WHERE id = ?")
             ->execute([(int)$p['id']]);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    // Access waiting for this policy (Access-Module-Design stage 4) is given now. After the
    // commit, and never able to undo the acceptance: a failure is logged and shows as a
    // failed change on the access service, like any other.
    if (!$learner->isAnalyst()) {
        try {
            require_once __DIR__ . '/../services/access_services.php';
            AccessServicesService::afterPolicyAccepted($conn, $learner->id(), $courseId);
        } catch (Throwable $e) {
            error_log('policy accepted -> access: ' . $e->getMessage());
        }
    }
    return lmsPolicyLatestAcceptance($conn, lmsPolicyCourse($conn, $courseId), $learner);
}

/** The active policy courses for an article - for Knowledge's Policy badge and the new-version question. */
function lmsPolicyCoursesForArticle(PDO $conn, int $articleId): array
{
    try {
        $st = $conn->prepare("SELECT id, title, policy_version FROM lms_courses
                               WHERE policy_article_id = ? AND content_type = 'policy' AND is_active = 1 ORDER BY id");
        $st->execute([$articleId]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'policy_version' => (int)$r['policy_version']],
            $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable) {
        return [];   // before Database Verification adds policy_article_id: no policies yet
    }
}

/**
 * May this analyst ask everyone to accept a policy again? An LMS manager, or the owner of the
 * policy's article - the person Knowledge already names as responsible for it. Anyone else who
 * saves a new version is told an LMS manager can do it from the policy's page.
 */
function lmsPolicyMayRequireAgain(PDO $conn, int $analystId, array $course): bool
{
    if (lmsCanManage($conn, $analystId)) return true;
    return $course['article_owner_id'] !== null && (int)$course['article_owner_id'] === $analystId;
}

/**
 * Everyone must accept again: the version in force becomes the article's current version,
 * everyone's progress goes back to not started, and every assignment gets a deadline $days from
 * today. Old acceptances stay, recorded against the version they were for. Logged to
 * system_logs. Returns how many people had accepted and now must again.
 */
function lmsPolicyRequireAgain(PDO $conn, int $courseId, int $byAnalystId, int $days = LMS_POLICY_REACCEPT_DAYS): int
{
    $course = lmsPolicyCourse($conn, $courseId);
    if (!$course) throw new InvalidArgumentException(t('lms.policy.err_not_policy'));
    if (lmsPolicyArticleProblem($course) !== null) throw new InvalidArgumentException(t('lms.policy.err_unavailable'));
    $days = max(1, min(365, $days));
    $version = (int)$course['article_version'];

    $conn->beginTransaction();
    try {
        $conn->prepare("UPDATE lms_courses SET policy_version = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")
             ->execute([$version, $courseId]);
        $st = $conn->prepare("UPDATE lms_progress SET status = 'not_started', completion_datetime = NULL, updated_datetime = UTC_TIMESTAMP()
                               WHERE course_id = ? AND status IN ('completed', 'passed')");
        $st->execute([$courseId]);
        $reset = $st->rowCount();
        // A deadline is the end of a day in the install's own sense: stored as midnight, as the
        // Assign dialog stores a picked date.
        $conn->prepare("UPDATE lms_course_assignments SET deadline = DATE_ADD(CURDATE(), INTERVAL ? DAY) WHERE course_id = ?")
             ->execute([$days, $courseId]);
        $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('lms_policy_reaccept', ?, ?, UTC_TIMESTAMP())")
             ->execute([$byAnalystId, json_encode(['course_id' => $courseId, 'article_id' => (int)$course['policy_article_id'],
                        'version' => $version, 'people_reset' => $reset, 'days' => $days])]);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return $reset;
}

/**
 * Everyone a policy reaches and where they stand, for its page and the CSV:
 * [learner_type, learner_id, name, deadline, state, accepted_version, accepted_datetime].
 * state: 'accepted' (a version that counts), 'again' (accepted an older version, must accept
 * the current one), 'overdue', 'outstanding'. Sorted: overdue, outstanding, again, accepted.
 */
function lmsPolicyReport(PDO $conn, int $courseId): array
{
    $course = lmsPolicyCourse($conn, $courseId);
    if (!$course) return [];
    lmsJoinersRecord($conn, null, $courseId);   // later joiners' own deadlines, now (stage 2)
    $reach = lmsAssignedLearnersSql($conn);
    // One row per person: two routes to the same person can carry two deadlines - the earliest wins.
    $st = $conn->prepare("SELECT r.learner_type, r.learner_id, MIN(r.deadline) AS deadline
                            FROM $reach r WHERE r.course_id = ? GROUP BY r.learner_type, r.learner_id");
    $st->execute([$courseId]);
    $people = $st->fetchAll(PDO::FETCH_ASSOC);

    $acc = [];
    $a = $conn->prepare("SELECT learner_type, learner_id, article_version, accepted_datetime, learner_name
                           FROM lms_policy_acceptances WHERE course_id = ? ORDER BY accepted_datetime, id");
    $a->execute([$courseId]);
    foreach ($a->fetchAll(PDO::FETCH_ASSOC) as $r) $acc[$r['learner_type'] . ':' . $r['learner_id']] = $r;   // the latest wins

    $names = lmsPolicyNames($conn, $people);
    $out = [];
    foreach ($people as $p) {
        $k = $p['learner_type'] . ':' . $p['learner_id'];
        $last = $acc[$k] ?? null;
        $counts = $last && (int)$last['article_version'] >= (int)$course['policy_version'];
        $state = $counts ? 'accepted'
            : (lmsIsOverdue($p['deadline'], 'not_started') ? 'overdue' : ($last ? 'again' : 'outstanding'));
        $out[] = [
            'learner_type' => $p['learner_type'], 'learner_id' => (int)$p['learner_id'],
            'name' => $names[$k] ?? ($last['learner_name'] ?? ''),
            'deadline' => $p['deadline'], 'state' => $state,
            'accepted_version' => $last ? (int)$last['article_version'] : null,
            'accepted_datetime' => $last['accepted_datetime'] ?? null,
        ];
    }
    $order = ['overdue' => 0, 'outstanding' => 1, 'again' => 2, 'accepted' => 3];
    usort($out, fn($x, $y) => [$order[$x['state']], mb_strtolower($x['name'])] <=> [$order[$y['state']], mb_strtolower($y['name'])]);
    return $out;
}

/** Display names for [learner_type, learner_id] rows, keyed 'type:id'. */
function lmsPolicyNames(PDO $conn, array $people): array
{
    $ids = ['analyst' => [], 'user' => []];
    foreach ($people as $p) $ids[$p['learner_type']][] = (int)$p['learner_id'];
    $names = [];
    if ($ids['analyst']) {
        $in = implode(',', array_fill(0, count($ids['analyst']), '?'));
        $st = $conn->prepare("SELECT id, full_name FROM analysts WHERE id IN ($in)");
        $st->execute($ids['analyst']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $names['analyst:' . $r['id']] = (string)$r['full_name'];
    }
    if ($ids['user']) {
        $in = implode(',', array_fill(0, count($ids['user']), '?'));
        $st = $conn->prepare("SELECT id, COALESCE(NULLIF(display_name, ''), email, username) AS name FROM users WHERE id IN ($in)");
        $st->execute($ids['user']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $names['user:' . $r['id']] = (string)$r['name'];
    }
    return $names;
}

/** Every acceptance of a policy, newest first - the full record, older versions included. */
function lmsPolicyHistory(PDO $conn, int $courseId, int $limit = 1000): array
{
    $st = $conn->prepare("SELECT learner_type, learner_id, learner_name, article_version, accepted_datetime, ip_address
                            FROM lms_policy_acceptances WHERE course_id = ? ORDER BY accepted_datetime DESC, id DESC LIMIT " . max(1, min(10000, $limit)));
    $st->execute([$courseId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ── "What changed?" (Policies-Design stage 2) ───────────────────────────────

/** A policy's text as paragraphs of plain text - block elements split, tags and spare spaces gone. */
function lmsPolicyParagraphs(string $html): array
{
    $text = preg_replace('#<\s*(br|/p|/li|/h[1-6]|/div|/tr|/blockquote)[^>]*>#i', "\n", $html);
    $text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $out = [];
    foreach (preg_split('/\n+/', $text) as $line) {
        $line = trim(preg_replace('/\s+/u', ' ', $line));
        if ($line !== '') $out[] = $line;
    }
    return $out;
}

/**
 * What changed between two versions of a policy, worked out IN CODE: the paragraphs taken out
 * and the paragraphs put in, by a longest-common-subsequence over paragraphs (cheap at any
 * length a policy has). The AI only puts this into words; it never sees anything else.
 *
 * @return array{removed: list<string>, added: list<string>}
 */
function lmsPolicyDiff(array $old, array $new): array
{
    $old = array_slice($old, 0, 600);
    $new = array_slice($new, 0, 600);
    $n = count($old); $m = count($new);
    $L = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $L[$i][$j] = $old[$i] === $new[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
        }
    }
    $removed = []; $added = []; $i = 0; $j = 0;
    while ($i < $n && $j < $m) {
        if ($old[$i] === $new[$j]) { $i++; $j++; }
        elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) { $removed[] = $old[$i++]; }
        else { $added[] = $new[$j++]; }
    }
    while ($i < $n) $removed[] = $old[$i++];
    while ($j < $m) $added[] = $new[$j++];
    return ['removed' => $removed, 'added' => $added];
}

/** Is "What changed?" available - LMS AI set up (LMS -> Settings)? */
function lmsPolicyWhatChangedReady(PDO $conn): bool
{
    try {
        require_once __DIR__ . '/../ai_settings.php';
        return aiFeatureReady($conn, 'lms_ai');
    } catch (Throwable) {
        return false;
    }
}

/**
 * Explain, for one learner, what changed between the version of a policy they accepted and the
 * one they are asked to accept now. Plain text. Throws InvalidArgumentException with a message
 * for the person when there is nothing to compare.
 */
function lmsPolicyWhatChanged(PDO $conn, array $course, LmsLearner $learner): string
{
    $mine = lmsPolicyLatestAcceptance($conn, $course, $learner);
    if (!$mine || $mine['counts']) throw new InvalidArgumentException(t('lms.policy.err_nothing_changed'));
    if (!lmsPolicyWhatChangedReady($conn)) throw new InvalidArgumentException(t('lms.policy.err_no_ai'));
    // knowledge_article_versions keeps each earlier text under the number it had then.
    $st = $conn->prepare("SELECT body FROM knowledge_article_versions WHERE article_id = ? AND version = ? ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$course['policy_article_id'], (int)$mine['article_version']]);
    $oldBody = $st->fetchColumn();
    if ($oldBody === false) throw new InvalidArgumentException(t('lms.policy.err_old_version_gone'));
    $diff = lmsPolicyDiff(lmsPolicyParagraphs((string)$oldBody), lmsPolicyParagraphs((string)$course['article_body']));
    if (!$diff['removed'] && !$diff['added']) return t('lms.policy.no_text_change');

    require_once __DIR__ . '/../ai_settings.php';
    require_once __DIR__ . '/../ai_provider.php';
    require_once __DIR__ . '/../ai_conversation.php';
    $clip = fn(array $a) => implode("\n", array_map(fn($p) => '- ' . mb_substr($p, 0, 600), array_slice($a, 0, 40)));
    $user = "Policy: " . $course['article_title'] . "\n"
          . "The person accepted version " . $mine['article_version'] . "; they are now asked to accept version " . $course['article_version'] . ".\n\n"
          . "Paragraphs TAKEN OUT:\n" . ($diff['removed'] ? $clip($diff['removed']) : '(none)') . "\n\n"
          . "Paragraphs PUT IN:\n" . ($diff['added'] ? $clip($diff['added']) : '(none)');
    $system = "You explain to an employee what changed in a company policy since the version they last accepted, so they know what to look at before accepting the new one. "
            . "You are given only the paragraphs taken out and put in, worked out by code. Say what changed in 2 to 6 short lines, each starting \"- \", most important first; "
            . "pair a paragraph taken out with the one that replaced it when they are clearly the same rule changed. Use only what you are given - never invent a change - "
            . "and give no legal advice. Tell them to read the whole policy before accepting. Plain text, no markdown symbols. Answer in " . aiConversationLanguage() . ".";
    $res = aiProviderChat(aiSettingsLoad($conn, 'lms_ai'), [
        'system' => $system, 'user' => $user, 'max_tokens' => 500, 'temperature' => 0.2, 'title' => 'FreeITSM LMS',
    ]);
    $answer = trim((string)($res['content'] ?? ''));
    if ($answer === '') throw new InvalidArgumentException(t('lms.policy.err_no_answer'));
    return $answer;
}
