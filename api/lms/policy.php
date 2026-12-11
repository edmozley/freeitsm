<?php
/**
 * LMS API: policies (Policies-Design, stage 1). One endpoint, gated per action:
 *
 * The learner (an analyst, or a portal user with ?as=portal - LmsLearner::fromRequest()):
 *   GET  ?course_id=N                      the policy to read: its title, the article's text and
 *                                          version, and the person's own latest acceptance.
 *                                          Only a policy assigned to them (or any, for a manager).
 *   POST {action:'accept', course_id, version}
 *                                          accept the version that was on screen
 *
 * Managing (lms.manage, unless said):
 *   GET  ?course_id=N&view=report          everyone it reaches and where they stand, and the record
 *   GET  ?course_id=N&view=csv             the same as a CSV download
 *   GET  ?article_id=N                     the policies an article is (Knowledge's badge and the
 *                                          new-version question) - Knowledge access is enough;
 *                                          says whether this person may ask everyone again
 *   POST {action:'create', article_id, title?, description?}
 *   POST {action:'require_again', course_id, days?}
 *                                          an LMS manager or the article's owner
 *
 * The article body goes out as stored (Knowledge keeps TinyMCE HTML verbatim); the player renders
 * it through safeHtmlFragment() (assets/js/safe-html.js), as the portal's Help Centre does,
 * because analyst-written markup is moving into another person's session.
 * CSRF: every POST is checked by the central guard (includes/request_guard.php).
 *
 * @wiki Policies-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/rbac.php';
require_once '../../includes/lms/policies.php';
I18n::initFromSession();

$conn = connectToDatabase();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];
$action = (string)($in['action'] ?? '');
$view = (string)($_GET['view'] ?? '');

/** Sends a JSON answer and stops. */
function lmsPolicyOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit;
}

try {
    // ── The learner ─────────────────────────────────────────────────────────
    if (($method === 'GET' && isset($_GET['course_id']) && $view === '') || $action === 'accept' || $action === 'what_changed') {
        $learner = LmsLearner::fromRequest();
        if (!$learner) lmsPolicyOut(['success' => false, 'error' => 'Not authenticated'], 401);
        if ($learner->isAnalyst()) requireModuleAccessJson('lms');
        $courseId = (int)($_GET['course_id'] ?? $in['course_id'] ?? 0);
        requireLmsCourseAccessJson($conn, $courseId);   // assigned to them, or a manager (Preview)
        $course = lmsPolicyCourse($conn, $courseId);
        if (!$course) lmsPolicyOut(['success' => false, 'error' => t('lms.policy.err_not_policy')], 404);

        if ($action === 'what_changed') {   // Policies-Design stage 2 - the learner's own older acceptance only
            if (lmsPolicyArticleProblem($course, $learner) !== null) lmsPolicyOut(['success' => false, 'error' => t('lms.policy.err_unavailable')], 400);
            lmsPolicyOut(['success' => true, 'summary' => lmsPolicyWhatChanged($conn, $course, $learner)]);
        }
        if ($action === 'accept') {
            $acc = lmsPolicyAccept($conn, $learner, $courseId, (int)($in['version'] ?? 0),
                $_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null);
            lmsPolicyOut(['success' => true, 'acceptance' => $acc]);
        }
        $problem = lmsPolicyArticleProblem($course, $learner);   // per learner: analysts-only articles are not for the portal
        lmsPolicyOut([
            'success' => true,
            'course'  => ['id' => (int)$course['id'], 'title' => $course['title'], 'description' => (string)$course['description']],
            'problem' => $problem,
            'article' => $problem ? null : [
                'title' => $course['article_title'], 'body' => (string)$course['article_body'], 'version' => (int)$course['article_version'],
            ],
            'required_version' => (int)$course['policy_version'],
            'mine' => lmsPolicyLatestAcceptance($conn, $course, $learner),
            'ai_ready' => lmsPolicyWhatChangedReady($conn),   // "What changed?" (stage 2)
        ]);
    }

    // ── Everything else is analysts only ────────────────────────────────────
    if (!isset($_SESSION['analyst_id'])) lmsPolicyOut(['success' => false, 'error' => 'Not authenticated'], 401);
    $me = (int)$_SESSION['analyst_id'];

    // Knowledge asks: is this article a policy, and may I ask everyone again?
    if ($method === 'GET' && isset($_GET['article_id'])) {
        requireModuleAccessJson('knowledge');
        $out = [];
        foreach (lmsPolicyCoursesForArticle($conn, (int)$_GET['article_id']) as $p) {
            $c = lmsPolicyCourse($conn, $p['id']);
            $out[] = $p + ['may_require_again' => $c && lmsPolicyMayRequireAgain($conn, $me, $c)];
        }
        lmsPolicyOut(['success' => true, 'policies' => $out, 'can_manage' => lmsCanManage($conn, $me)]);
    }

    if ($action === 'require_again') {
        $courseId = (int)($in['course_id'] ?? 0);
        $course = lmsPolicyCourse($conn, $courseId);
        if (!$course) lmsPolicyOut(['success' => false, 'error' => t('lms.policy.err_not_policy')], 404);
        if (!lmsPolicyMayRequireAgain($conn, $me, $course)) lmsPolicyOut(['success' => false, 'error' => t('lms.policy.err_may_not_reaccept')], 403);
        $reset = lmsPolicyRequireAgain($conn, $courseId, $me, (int)($in['days'] ?? LMS_POLICY_REACCEPT_DAYS));
        lmsPolicyOut(['success' => true, 'people_reset' => $reset]);
    }

    requireCapabilityJson(Cap::LMS_MANAGE);

    if ($action === 'create') {
        $id = lmsPolicyCreate($conn, (int)($in['article_id'] ?? 0), (string)($in['title'] ?? ''), trim((string)($in['description'] ?? '')), $me);
        lmsPolicyOut(['success' => true, 'id' => $id]);
    }

    if ($method === 'GET' && ($view === 'report' || $view === 'csv')) {
        $courseId = (int)($_GET['course_id'] ?? 0);
        $course = lmsPolicyCourse($conn, $courseId);
        if (!$course) lmsPolicyOut(['success' => false, 'error' => t('lms.policy.err_not_policy')], 404);
        $rows = lmsPolicyReport($conn, $courseId);
        if ($view === 'csv') {
            $name = preg_replace('/[^A-Za-z0-9 _.-]+/', '-', (string)$course['title']) ?: 'policy';
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . ' - acceptance ' . gmdate('Y-m-d') . '.csv"');
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");   // so Excel reads it as UTF-8
            fputcsv($f, [t('lms.policy.col_person'), t('lms.policy.col_kind'), t('lms.policy.col_state'), t('lms.policy.col_version'),
                         t('lms.policy.col_accepted'), t('lms.policy.col_deadline')]);
            foreach ($rows as $r) {
                // TRAP: a name that starts with = + - @ is a formula to Excel - prefix it with '.
                $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v;
                fputcsv($f, [$safe($r['name']), t('lms.policy.kind_' . $r['learner_type']), t('lms.policy.state_' . $r['state']),
                             $r['accepted_version'], $r['accepted_datetime'] ? $r['accepted_datetime'] . ' UTC' : '', $r['deadline'] ? substr($r['deadline'], 0, 10) : '']);
            }
            fclose($f);
            exit;
        }
        $counts = array_count_values(array_column($rows, 'state'));
        lmsPolicyOut([
            'success' => true,
            'course'  => ['id' => (int)$course['id'], 'title' => $course['title'], 'policy_article_id' => (int)$course['policy_article_id'],
                          'article_title' => $course['article_title'], 'article_version' => $course['article_version'] === null ? null : (int)$course['article_version'],
                          'policy_version' => (int)$course['policy_version'], 'problem' => lmsPolicyArticleProblem($course),
                          // An analysts-only article assigned to people on the portal: they cannot read it.
                          'portal_blocked' => !lmsPolicyPortalCanRead($course) && (bool)array_filter($rows, fn($r) => $r['learner_type'] === 'user'),
                          'may_require_again' => lmsPolicyMayRequireAgain($conn, $me, $course)],
            'counts'  => ['accepted' => $counts['accepted'] ?? 0, 'again' => $counts['again'] ?? 0, 'outstanding' => $counts['outstanding'] ?? 0, 'overdue' => $counts['overdue'] ?? 0],
            'people'  => $rows,
            'history' => lmsPolicyHistory($conn, $courseId, 500),
        ]);
    }

    lmsPolicyOut(['success' => false, 'error' => 'Unknown request.'], 400);
} catch (InvalidArgumentException $e) {
    lmsPolicyOut(['success' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('lms policy: ' . $e->getMessage());
    lmsPolicyOut(['success' => false, 'error' => t('lms.policy.err_failed')], 500);
}
