<?php
/**
 * The project report (discussion #394): one project as a printable page - its overview,
 * plan, timeline, people, tasks and, if chosen, its risks and issues - for managers,
 * stakeholders and suppliers. projects/report.php lays it out; Print -> Save as PDF makes
 * the file, the same route as the ticket case report (the browser prints every script the
 * screen can show; the PDF standard fonts would not).
 *
 * 🔑 It reads EXACTLY what the project page reads - ProjectsService::loadForActor() (company
 * scope and members-only projects: a project you cannot open is not found) and the same
 * projectDetail() / members() / projectMilestones() / raid() calls api/projects/get.php
 * makes - so a report can never show more than the page shows the same person.
 *
 * Left out on purpose, whatever is ticked: email addresses, money (the budget), the business
 * case and stakeholder analysis (power, interest, stance). A report may go to a supplier;
 * those stay on the project page.
 *
 * @wiki Project-Report-Developer-Guide
 */
require_once __DIR__ . '/../services/projects.php';
require_once __DIR__ . '/../services/project_tools.php';
require_once __DIR__ . '/read.php';
require_once __DIR__ . '/milestones.php';

final class ProjectReport
{
    /** Every section, in print order. */
    const SECTIONS = ['overview', 'plan', 'timeline', 'people', 'tasks', 'raid'];
    /** Ticked when the page first opens. Risks and issues are opt-in: a report may go outside. */
    const DEFAULT_SECTIONS = ['overview', 'plan', 'timeline', 'people', 'tasks'];
    /** The RAID entries the report lists: what could still go wrong. Decisions and lessons stay on the project. */
    const RAID_TYPES = ['risk', 'assumption', 'issue', 'dependency'];

    /**
     * The choices from the query string. Before the panel is used (no "set"), the defaults;
     * after, exactly what is ticked - so unticking everything really gives an empty choice.
     *
     * @param array $q  $_GET: set, s[] (sections), done (finished tasks too)
     * @return array{sections: string[], done: bool}
     */
    public static function options(array $q): array
    {
        if (empty($q['set'])) return ['sections' => self::DEFAULT_SECTIONS, 'done' => true];
        $s = array_values(array_intersect(self::SECTIONS, array_map('strval', (array)($q['s'] ?? []))));
        return ['sections' => $s, 'done' => !empty($q['done'])];
    }

    /**
     * Everything the report shows, or null when the project does not exist or this person
     * cannot open it (the page then says "not found", as the project page does).
     */
    public static function build(PDO $conn, ActorContext $ctx, int $projectId, array $opt): ?array
    {
        try {
            $row = ProjectsService::loadForActor($conn, $ctx, $projectId);
        } catch (ServiceError $e) {
            return null;
        }
        $pid = (int)$row['id'];
        $detail = projectDetail($conn, $row);
        $p = $detail['project'];

        $tasks = $detail['tasks'];
        if (!$opt['done']) $tasks = array_values(array_filter($tasks, fn($t) => empty($t['is_closed'])));
        $byStage = [];
        foreach ($tasks as $t) $byStage[(int)($t['project_stage_id'] ?? 0)][] = $t;

        $today = date('Y-m-d');
        $overdue = 0;
        foreach ($detail['tasks'] as $t) {
            if (empty($t['is_closed']) && !empty($t['due_date']) && substr((string)$t['due_date'], 0, 10) < $today) $overdue++;
        }

        // People: who they are and what they do - no emails, no stakeholder scores.
        $people = array_map(fn($m) => [
            'name'         => (string)($m['name'] ?? ''),
            'kind'         => (string)($m['kind'] ?? ''),
            'role'         => $m['role_name'] ?? null,
            'job_title'    => $m['job_title'] ?? null,
            'organisation' => $m['supplier_name'] ?? null,
        ], ProjectToolsService::members($conn, $pid));

        $raid = [];
        if (in_array('raid', $opt['sections'], true)) {
            foreach (ProjectToolsService::raid($conn, $pid) as $r) {
                // What could still go wrong, open now - not the decision log or the lessons.
                if (($r['status'] ?? '') === 'closed' || !in_array($r['type'] ?? '', self::RAID_TYPES, true)) continue;
                $raid[] = $r;
            }
            usort($raid, fn($a, $b) => ((int)($b['score'] ?? 0)) <=> ((int)($a['score'] ?? 0)));
        }

        return [
            'project'    => $p,
            'code'       => $p['code'] ?? projectCode($pid, $p['number'] ?? null),
            'stages'     => $detail['stages'],
            'tasks'      => $tasks,
            'by_stage'   => $byStage,
            'all_total'  => count($detail['tasks']),
            'all_done'   => count(array_filter($detail['tasks'], fn($t) => !empty($t['is_closed']))),
            'overdue'    => $overdue,
            'milestones' => projectMilestonesReady($conn) ? projectMilestones($conn, $pid) : [],
            'people'     => $people,
            'raid'       => $raid,
            'options'    => $opt,
            'produced_utc' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * The timeline's extent: from the earliest to the latest date anything on the plan has
     * (the project, its stages, milestones and tasks), or null when nothing has a date.
     *
     * @return array{0:string,1:string}|null  [from, to] as Y-m-d, to >= from
     */
    public static function span(array $r): ?array
    {
        $d = [];
        foreach (['start_date', 'target_end_date', 'actual_end_date'] as $k) if (!empty($r['project'][$k])) $d[] = substr((string)$r['project'][$k], 0, 10);
        foreach ($r['stages'] as $s) foreach (['start_date', 'end_date'] as $k) if (!empty($s[$k])) $d[] = substr((string)$s[$k], 0, 10);
        foreach ($r['milestones'] as $m) if (!empty($m['due_date'])) $d[] = substr((string)$m['due_date'], 0, 10);
        foreach ($r['tasks'] as $t) foreach (['start_date', 'due_date'] as $k) if (!empty($t[$k])) $d[] = substr((string)$t[$k], 0, 10);
        $d = array_filter($d, fn($x) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $x));
        if (!$d) return null;
        sort($d);
        $from = reset($d); $to = end($d);
        if ($to === $from) $to = date('Y-m-d', strtotime($from . ' +1 day'));
        return [$from, $to];
    }

    /** Printing is a line in the project's history: who sent the project out, and which parts. */
    public static function recordExport(PDO $conn, array $r, int $analystId): void
    {
        ProjectsService::audit($conn, (int)$r['project']['id'], $analystId, 'report_printed', null, implode(', ', $r['options']['sections']));
    }
}
