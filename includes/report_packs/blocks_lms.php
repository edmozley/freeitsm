<?php
/**
 * Report Pack blocks for the LMS - policies (Policies-Design stage 2, 11 December 2026).
 *
 *   lms.policies   one row per policy: the version in force, how many have accepted it, must
 *                  accept again, have not yet, are overdue, and the share accepted - or, with
 *                  show = 'people', everyone outstanding or overdue on each policy.
 *
 * A snapshot of NOW, not of the period: acceptance has no period - the question an auditor asks
 * is "who has accepted the version in force", today. Worked out by lmsPolicyReport(), the same
 * as the policy's own page, so a pack and the page cannot disagree. The LMS has no company, so
 * the pack's company does not narrow it.
 *
 * @wiki Policies-Developer-Guide
 */

require_once __DIR__ . '/../lms/policies.php';

/**
 * The policy acceptance block.
 *
 * @param array $o  rpCleanOpts() options: show ('summary' | 'people'), limit
 */
function rpLmsPolicies(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $policies = $conn->query("SELECT id, title FROM lms_courses WHERE content_type = 'policy' AND is_active = 1 ORDER BY title")->fetchAll(PDO::FETCH_ASSOC);
    $limit = (int)($o['limit'] ?? 200);
    $rows = [];
    $colour = ['overdue' => '#d13438', 'outstanding' => '#6b7280', 'again' => '#b45309'];
    foreach ($policies as $p) {
        $report = lmsPolicyReport($conn, (int)$p['id']);
        if (($o['show'] ?? 'summary') === 'people') {
            foreach ($report as $r) {
                if ($r['state'] === 'accepted') continue;
                $rows[] = [
                    'policy' => (string)$p['title'],
                    'person' => (string)$r['name'],
                    'state'  => ['pill' => t('lms.policy.state_' . $r['state']), 'colour' => $colour[$r['state']] ?? '#6b7280'],
                    'deadline' => $r['deadline'] ? rpFmtDate(substr((string)$r['deadline'], 0, 10)) : '',
                ];
            }
            continue;
        }
        $n = array_count_values(array_column($report, 'state'));
        $total = count($report);
        $course = lmsPolicyCourse($conn, (int)$p['id']);
        $rows[] = [
            'policy'      => (string)$p['title'],
            'version'     => (string)($course['policy_version'] ?? ''),
            'accepted'    => (string)($n['accepted'] ?? 0),
            'again'       => (string)($n['again'] ?? 0),
            'outstanding' => (string)($n['outstanding'] ?? 0),
            'overdue'     => (string)($n['overdue'] ?? 0),
            'share'       => $total ? round(($n['accepted'] ?? 0) / $total * 100) . '%' : '-',
        ];
    }
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $columns = ($o['show'] ?? 'summary') === 'people'
        ? [
            ['key' => 'policy',   'label' => t('reporting.packs.lms.col_policy'),   'w' => 34],
            ['key' => 'person',   'label' => t('lms.policy.col_person'),           'w' => 30],
            ['key' => 'state',    'label' => t('lms.policy.col_state'),            'w' => 18],
            ['key' => 'deadline', 'label' => t('lms.policy.col_deadline'),         'w' => 18],
        ]
        : [
            ['key' => 'policy',      'label' => t('reporting.packs.lms.col_policy'),  'w' => 32],
            ['key' => 'version',     'label' => t('reporting.packs.lms.col_version'), 'w' => 10, 'align' => 'right'],
            ['key' => 'accepted',    'label' => t('lms.policy.state_accepted'),       'w' => 12, 'align' => 'right'],
            ['key' => 'again',       'label' => t('lms.policy.state_again'),          'w' => 12, 'align' => 'right'],
            ['key' => 'outstanding', 'label' => t('lms.policy.state_outstanding'),    'w' => 11, 'align' => 'right'],
            ['key' => 'overdue',     'label' => t('lms.policy.state_overdue'),        'w' => 11, 'align' => 'right'],
            ['key' => 'share',       'label' => t('reporting.packs.lms.col_share'),   'w' => 12, 'align' => 'right'],
        ];
    return ['kind' => 'table', 'rows' => $rows, 'columns' => $columns, 'snapshot' => true,
            'note' => $more ? t('reporting.packs.truncated', ['n' => $limit]) : null,
            'empty' => t(($o['show'] ?? 'summary') === 'people' ? 'reporting.packs.lms.empty_people' : 'reporting.packs.lms.empty')];
}
