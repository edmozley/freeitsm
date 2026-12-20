<?php
/**
 * Who sees the TASKS of a members-only project (GH #585).
 *
 * A members-only project (includes/projects/visibility.php) has always hidden the
 * project, not its tasks: "tasks stay Tasks records", seen by whoever the Tasks module
 * lets see them, with the project's name left off. That is still the default.
 *
 * Projects -> Settings -> General -> "Who sees the tasks of a members-only project":
 *   tasks    (default)  anyone the Tasks module shows them to - as always
 *   project             only those who may see the project (its team, the team of a
 *                       project above it, people who manage Projects), plus whoever the
 *                       task is assigned to or collaborating on it
 *
 * The assignee and collaborators always keep their own task: a task given to someone
 * outside the team must still reach them, which is why tasks were left visible.
 *
 * 🔑 ONE rule, used by every read that lists or opens tasks - the board, a task,
 * search, the calendar, tickets' task lists, the recent trail, people, previews,
 * reports, the REST API and the AI doors. A task somebody may not see is NOT FOUND to
 * them, as a hidden project is. tests/project-task-visibility.php fails if a read is
 * added that does not use it.
 *
 * TRAP: a SUBTASK may carry no project_id and belong to its parent's project; the rule
 * reads COALESCE(own project, parent's project), or subtasks would leak the content.
 */
require_once __DIR__ . '/visibility.php';
require_once __DIR__ . '/settings.php';

if (!defined('TASK_PROJECT_VISIBILITY_LOADED')) {
    define('TASK_PROJECT_VISIBILITY_LOADED', true);

    /** Is the setting at "only the project's team"? (And can the rule run at all yet?) */
    function taskProjectVisibilityOn(PDO $conn): bool
    {
        try {
            return projectVisibilityReady($conn) && projectSetting($conn, 'project_task_visibility') === 'project';
        } catch (Throwable $e) {
            return false;   // Projects not installed / settings unreadable: today's behaviour
        }
    }

    /**
     * " AND (...)" limiting the tasks aliased $t to those this analyst may see, with its
     * arguments. Empty when the setting is off, for the system (0) and for people who
     * manage Projects - so a query that appends it is unchanged for everyone else.
     *
     * @param string $t  the alias the calling query gives the tasks table
     * @param bool $systemSeesAll  no analyst (0, the system): true hides nothing, false hides
     *                             members-only projects' tasks (fail closed - search does this)
     */
    function taskVisibleSql(PDO $conn, int $analystId, string $t = 't', bool $systemSeesAll = true): array
    {
        if (!taskProjectVisibilityOn($conn)) return ['', []];
        $pid = "COALESCE($t.project_id, (SELECT tvpt.project_id FROM tasks tvpt WHERE tvpt.id = $t.parent_task_id))";
        if ($analystId <= 0) {
            return $systemSeesAll ? ['', []]
                : [" AND ($pid IS NULL OR NOT EXISTS (SELECT 1 FROM projects tvm WHERE tvm.id = $pid AND tvm.visibility = 'members'))", []];
        }
        if (projectSeesAllPrivate($conn, $analystId)) return ['', []];
        [$pSql, $pArgs] = projectVisibleSql($conn, $analystId, 'tvp');
        return [" AND ($pid IS NULL
                     OR $t.assigned_analyst_id = ?
                     OR EXISTS (SELECT 1 FROM task_collaborators tvc WHERE tvc.task_id = $t.id AND tvc.analyst_id = ?)
                     OR NOT EXISTS (SELECT 1 FROM projects tvm WHERE tvm.id = $pid AND tvm.visibility = 'members')
                     OR EXISTS (SELECT 1 FROM projects tvp WHERE tvp.id = $pid $pSql))",
                array_merge([$analystId, $analystId], $pArgs)];
    }

    /** May this analyst see this task? The same rule, for one task by id. */
    function taskVisibleTo(PDO $conn, int $analystId, int $taskId): bool
    {
        [$sql, $args] = taskVisibleSql($conn, $analystId, 't');
        if ($sql === '') return true;
        $st = $conn->prepare("SELECT 1 FROM tasks t WHERE t.id = ? $sql");
        $st->execute(array_merge([$taskId], $args));
        return (bool)$st->fetchColumn();
    }
}
