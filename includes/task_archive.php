<?php
/**
 * Archiving done tasks (GH #442) - a done or cancelled task leaves the board and the
 * list, and is kept in Tasks -> Archived, where it can be found and restored.
 *
 * Two ways in, as Ed chose:
 *   - BY HAND: Archive on a done task, or Archive on a closed column of the board.
 *     Sets tasks.archived_datetime.
 *   - AUTOMATICALLY: a task done more than N days ago (Tasks -> Settings -> Archive,
 *     tasks_archive_after_days, default 30, 0 = never). Worked out when tasks are read,
 *     not written by a job: there is nothing to schedule, an install that never sets it
 *     up still gets it, and changing N takes effect at once in both directions.
 *
 * Restore clears archived_datetime and stamps restored_datetime, which gives the task
 * another N days on the board before the automatic rule takes it again - otherwise a
 * task done 40 days ago would vanish the moment it was restored.
 *
 * TRAP: archived is only ever true for a task in a CLOSED status. Reopening a task, by
 * any path (the board, the API, a workflow), brings it straight back - no code has to
 * remember to clear the archive mark.
 *
 * Subtasks go with their parent: a subtask whose parent is archived is not listed on its
 * own either (see api/tasks/list.php).
 *
 * Only the board and list views drop archived tasks. History, the evidence report,
 * projects, follow-ups and links all still see them - archiving hides, it removes nothing.
 */

require_once __DIR__ . '/service_context.php';

const TASK_ARCHIVE_DEFAULT_DAYS = 30;
const TASK_ARCHIVE_MAX_DAYS     = 3650;

/** Whether Database Verification has added the archive columns. */
function taskArchiveReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try {
            $ready[$k] = (bool)$conn->query("SHOW COLUMNS FROM tasks LIKE 'archived_datetime'")->fetchColumn()
                      && (bool)$conn->query("SHOW COLUMNS FROM tasks LIKE 'restored_datetime'")->fetchColumn();
        } catch (Throwable $e) {
            $ready[$k] = false;
        }
    }
    return $ready[$k];
}

/**
 * GH #460: what Hide done does to the closed (Done, Cancelled) columns of the status board.
 * 'keep' - they stay, empty, with a count, so a card can still be dragged there (#442, the default);
 * 'drop' - they leave the board, and the count moves beside the Hide done switch.
 */
function taskHideDoneColumns(PDO $conn): string
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_hide_done_columns'");
        $st->execute();
        return $st->fetchColumn() === 'drop' ? 'drop' : 'keep';
    } catch (Throwable $e) {
        return 'keep';
    }
}

/** Days after completion that a task archives itself; 0 = never. */
function taskArchiveDays(PDO $conn): int
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_archive_after_days'");
        $st->execute();
        $v = $st->fetchColumn();
    } catch (Throwable $e) {
        $v = false;
    }
    if ($v === false || $v === null || $v === '') return TASK_ARCHIVE_DEFAULT_DAYS;
    return max(0, min(TASK_ARCHIVE_MAX_DAYS, (int)$v));
}

/**
 * SQL that is true when the task aliased $t (with its status aliased $s) is archived.
 * '0' when the columns are not there yet, so every caller can use it unconditionally.
 * $days is an int clamped by taskArchiveDays(), so it is safe to inline.
 */
function taskArchivedSql(PDO $conn, string $t = 't', string $s = 'ts'): string
{
    if (!taskArchiveReady($conn)) return '0';
    $days = taskArchiveDays($conn);
    $auto = $days > 0
        ? " OR ($t.completed_datetime IS NOT NULL AND $t.completed_datetime < UTC_TIMESTAMP() - INTERVAL $days DAY"
          . " AND ($t.restored_datetime IS NULL OR $t.restored_datetime < UTC_TIMESTAMP() - INTERVAL $days DAY))"
        : '';
    return "(COALESCE($s.is_closed, 0) = 1 AND ($t.archived_datetime IS NOT NULL$auto))";
}

/**
 * Archive tasks by hand. Each must be one the analyst can change and in a closed status;
 * anything else is skipped and counted, never half-done silently.
 *
 * @param int[] $taskIds
 * @return array{archived:int, skipped:int}
 */
function taskArchive(PDO $conn, ActorContext $ctx, array $taskIds): array
{
    require_once __DIR__ . '/services/tasks.php';
    require_once __DIR__ . '/services/task_history.php';
    if (!taskArchiveReady($conn)) throw new ServiceError('validation', 'disabled', 'Run System → Database Verification first.');
    TasksService::assertCanWrite($conn, $ctx);
    $ids = array_values(array_unique(array_filter(array_map('intval', $taskIds), fn($i) => $i > 0)));
    if (!$ids) throw new ServiceError('validation', 'invalid_field', 'No tasks to archive.');
    if (count($ids) > 1000) throw new ServiceError('validation', 'invalid_field', 'Archive at most 1,000 tasks at a time.');

    $archived = 0; $skipped = 0;
    $get = $conn->prepare("SELECT t.id, t.archived_datetime, ts.is_closed, ts.name AS status
                             FROM tasks t LEFT JOIN task_statuses ts ON ts.id = t.status_id WHERE t.id = ?");
    $set = $conn->prepare("UPDATE tasks SET archived_datetime = UTC_TIMESTAMP() WHERE id = ? AND archived_datetime IS NULL");
    foreach ($ids as $id) {
        if ($ctx->actorId > 0 && !analystCanAccessTask($conn, $ctx->actorId, $id)) { $skipped++; continue; }
        $get->execute([$id]);
        $row = $get->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_closed'] !== 1 || $row['archived_datetime'] !== null) { $skipped++; continue; }
        $set->execute([$id]);
        if ($set->rowCount() === 1) {
            $archived++;
            TaskHistory::record($conn, $id, 'archived', $ctx, null, $row['status']);
        } else {
            $skipped++;
        }
    }
    return ['archived' => $archived, 'skipped' => $skipped];
}

/** Bring a task back to the board, by hand or automatically archived. */
function taskRestore(PDO $conn, ActorContext $ctx, int $taskId): void
{
    require_once __DIR__ . '/services/tasks.php';
    require_once __DIR__ . '/services/task_history.php';
    if (!taskArchiveReady($conn)) throw new ServiceError('validation', 'disabled', 'Run System → Database Verification first.');
    TasksService::assertCanWrite($conn, $ctx);
    if ($taskId <= 0 || ($ctx->actorId > 0 && !analystCanAccessTask($conn, $ctx->actorId, $taskId))) {
        throw new ServiceError('not_found', 'not_found', 'Task not found.');
    }
    $st = $conn->prepare("SELECT 1 FROM tasks t LEFT JOIN task_statuses ts ON ts.id = t.status_id
                           WHERE t.id = ? AND " . taskArchivedSql($conn));
    $st->execute([$taskId]);
    if (!$st->fetchColumn()) throw new ServiceError('conflict', 'conflict', 'That task is not archived.');
    $conn->prepare("UPDATE tasks SET archived_datetime = NULL, restored_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$taskId]);
    TaskHistory::record($conn, $taskId, 'restored', $ctx);
}
