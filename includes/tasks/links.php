<?php
/**
 * Links between tasks (GH #441).
 *
 * Six kinds, fixed (agreed with the requester), stored in two places:
 *   waits_for / blocks       task_dependencies (the Projects finish-to-start table, 3.3.0),
 *                            now usable on any task - one concept, not a second "blocks"
 *   relates                  task_links, kind relates  - reads the same from both ends
 *   duplicates / duplicated  task_links, kind duplicates - task_id duplicates other_task_id
 *   cloned_from / cloned_to  task_links, kind clones     - task_id was cloned from other_task_id
 *   causes / caused_by       task_links, kind causes     - task_id causes other_task_id
 * Parent / child is subtasks (tasks.parent_task_id), shown where it always was.
 *
 * One row per link, read from both ends with each end's own word, so the two ends
 * can never disagree. Same company only; never to itself; loops of "waits for" refused.
 *
 * TRAP: the "blocked task cannot be completed" rule is a SETTING (tasks_block_completion,
 * default off), checked from ChecklistsService::assertTaskCompletionAllowed() - the one
 * gate every completion path already calls. Off by default because project dependencies
 * never stopped completion before.
 */

const TASK_LINK_STORED = ['relates', 'duplicates', 'clones', 'causes'];
/** What a person picks => [stored kind, reversed?] - "duplicated by X" is stored as X duplicates this. */
const TASK_LINK_CHOICES = [
    'relates'      => ['relates', false],
    'duplicates'   => ['duplicates', false],
    'duplicated'   => ['duplicates', true],
    'cloned_from'  => ['clones', false],
    'cloned_to'    => ['clones', true],
    'causes'       => ['causes', false],
    'caused_by'    => ['causes', true],
    'waits_for'    => ['dep', false],
    'blocks'       => ['dep', true],
];

function taskLinksReady(PDO $conn): bool
{
    static $r = [];
    $k = spl_object_id($conn);
    if (!isset($r[$k])) {
        try { $conn->query("SELECT 1 FROM task_links LIMIT 0"); $r[$k] = true; } catch (Throwable $e) { $r[$k] = false; }
    }
    return $r[$k];
}

/** Is "a task cannot be completed while a task it waits for is open" switched on? */
function taskBlockCompletionOn(PDO $conn): bool
{
    try {
        $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_block_completion'");
        $s->execute();
        return in_array(strtolower(trim((string)$s->fetchColumn())), ['1', 'on', 'true', 'yes'], true);
    } catch (Throwable $e) {
        return false;
    }
}

/** The open tasks this task waits for: [{id, title}]. */
function taskOpenBlockers(PDO $conn, int $taskId): array
{
    try {
        $s = $conn->prepare("SELECT b.id, b.title FROM task_dependencies d
                               JOIN tasks b ON b.id = d.depends_on_id
                          LEFT JOIN task_statuses st ON st.id = b.status_id
                              WHERE d.task_id = ? AND COALESCE(st.is_closed, 0) = 0
                              ORDER BY b.id");
        $s->execute([$taskId]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/** Refuses completion while a task it waits for is open - only when the setting is on. */
function taskAssertNotBlocked(PDO $conn, int $taskId): void
{
    if (!taskBlockCompletionOn($conn)) return;
    $open = taskOpenBlockers($conn, $taskId);
    if (!$open) return;
    throw new ServiceError('validation', 'blocked_by_open_task',
        'This task cannot be completed while a task it waits for is open: '
        . implode(', ', array_map(fn($b) => '#' . $b['id'] . ' ' . $b['title'], $open)));
}

/**
 * Every link of a task, as each reads from THIS task: [{key, kind (the word, e.g.
 * duplicated), other {id, title, status, is_closed}}]. Only tasks the analyst may see.
 */
function taskLinksFor(PDO $conn, int $taskId, int $analystId): array
{
    $out = [];
    $add = function (array $r, string $word, string $key) use (&$out, $conn, $analystId) {
        if (!analystCanAccessTask($conn, $analystId, (int)$r['id'])) return;
        $out[] = ['key' => $key, 'kind' => $word,
                  'other' => ['id' => (int)$r['id'], 'title' => $r['title'], 'status' => $r['status'], 'is_closed' => (bool)$r['is_closed']]];
    };
    $sel = "t.id, t.title, st.name AS status, COALESCE(st.is_closed, 0) AS is_closed";
    $deps = $conn->prepare("SELECT $sel, 'out' AS dir, d.id AS lid FROM task_dependencies d JOIN tasks t ON t.id = d.depends_on_id LEFT JOIN task_statuses st ON st.id = t.status_id WHERE d.task_id = ?
                            UNION ALL
                            SELECT $sel, 'in' AS dir, d.id AS lid FROM task_dependencies d JOIN tasks t ON t.id = d.task_id LEFT JOIN task_statuses st ON st.id = t.status_id WHERE d.depends_on_id = ?");
    $deps->execute([$taskId, $taskId]);
    foreach ($deps->fetchAll(PDO::FETCH_ASSOC) as $r) $add($r, $r['dir'] === 'out' ? 'waits_for' : 'blocks', 'dep:' . $r['lid']);
    if (taskLinksReady($conn)) {
        $words = ['relates' => ['relates', 'relates'], 'duplicates' => ['duplicates', 'duplicated'],
                  'clones' => ['cloned_from', 'cloned_to'], 'causes' => ['causes', 'caused_by']];
        $l = $conn->prepare("SELECT $sel, 'out' AS dir, l.kind, l.id AS lid FROM task_links l JOIN tasks t ON t.id = l.other_task_id LEFT JOIN task_statuses st ON st.id = t.status_id WHERE l.task_id = ?
                             UNION ALL
                             SELECT $sel, 'in' AS dir, l.kind, l.id AS lid FROM task_links l JOIN tasks t ON t.id = l.task_id LEFT JOIN task_statuses st ON st.id = t.status_id WHERE l.other_task_id = ?");
        $l->execute([$taskId, $taskId]);
        foreach ($l->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($words[$r['kind']])) continue;
            $add($r, $words[$r['kind']][$r['dir'] === 'out' ? 0 : 1], 'link:' . $r['lid']);
        }
    }
    return $out;
}

/** Would "a waits for b" close a loop? Walks what b waits for, transitively. */
function taskDependencyLoops(PDO $conn, int $a, int $b): bool
{
    $seen = [$b => true]; $frontier = [$b];
    $q = $conn->prepare("SELECT depends_on_id FROM task_dependencies WHERE task_id = ?");
    for ($i = 0; $frontier && $i < 500; $i++) {
        $next = [];
        foreach ($frontier as $t) {
            if ($t === $a) return true;
            $q->execute([$t]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) { $n = (int)$n; if (!isset($seen[$n])) { $seen[$n] = true; $next[] = $n; } }
        }
        $frontier = $next;
    }
    return isset($seen[$a]);
}

/**
 * Link two tasks. $choice is a TASK_LINK_CHOICES key, read from $taskId ("this task
 * duplicates / is duplicated by / waits for... $otherId"). Both in the same company,
 * both visible to the actor; a duplicate link is refused; each task's history records it.
 */
function taskLinkAdd(PDO $conn, ActorContext $ctx, int $taskId, int $otherId, string $choice): void
{
    if (!isset(TASK_LINK_CHOICES[$choice])) throw new ServiceError('validation', 'invalid_field', 'Choose what the link means.');
    if ($taskId === $otherId) throw new ServiceError('validation', 'invalid_field', 'A task cannot be linked to itself.');
    $t = $conn->prepare("SELECT id, title, tenant_id FROM tasks WHERE id IN (?, ?)");
    $t->execute([$taskId, $otherId]);
    $rows = []; foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['id']] = $r;
    if (count($rows) < 2 || !analystCanAccessTask($conn, $ctx->actorId, $taskId) || !analystCanAccessTask($conn, $ctx->actorId, $otherId)) {
        throw new ServiceError('not_found', 'not_found', 'Task not found.');
    }
    if (isMultiTenant($conn)) {
        $d = getDefaultTenantId($conn);
        $ta = $rows[$taskId]['tenant_id'] === null ? $d : (int)$rows[$taskId]['tenant_id'];
        $tb = $rows[$otherId]['tenant_id'] === null ? $d : (int)$rows[$otherId]['tenant_id'];
        if ($ta !== $tb) throw new ServiceError('validation', 'invalid_field', 'The two tasks belong to different companies.');
    }
    [$kind, $reversed] = TASK_LINK_CHOICES[$choice];
    [$from, $to] = $reversed ? [$otherId, $taskId] : [$taskId, $otherId];
    try {
        if ($kind === 'dep') {
            if (taskDependencyLoops($conn, $from, $to)) {
                throw new ServiceError('validation', 'invalid_field', 'That would make the tasks wait for each other.');
            }
            $conn->prepare("INSERT INTO task_dependencies (task_id, depends_on_id, lag_days, created_by_id, created_datetime) VALUES (?, ?, 0, ?, UTC_TIMESTAMP())")
                 ->execute([$from, $to, $ctx->actorId ?: null]);
        } else {
            if (!taskLinksReady($conn)) throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first.');
            // "relates" reads the same from both ends: one row whichever way it was made.
            if ($kind === 'relates' && $from > $to) [$from, $to] = [$to, $from];
            $dupe = $conn->prepare("SELECT 1 FROM task_links WHERE kind = ? AND ((task_id = ? AND other_task_id = ?) OR (? = 'relates' AND task_id = ? AND other_task_id = ?))");
            $dupe->execute([$kind, $from, $to, $kind, $to, $from]);
            if ($dupe->fetchColumn()) throw new ServiceError('conflict', 'conflict', 'These tasks are already linked that way.');
            $conn->prepare("INSERT INTO task_links (task_id, other_task_id, kind, created_by_id, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")
                 ->execute([$from, $to, $kind, $ctx->actorId ?: null]);
        }
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) == 1062) throw new ServiceError('conflict', 'conflict', 'These tasks are already linked that way.');
        throw $e;
    }
    taskLinkAudit($conn, $ctx, $taskId, $choice, null, '#' . $otherId . ' ' . $rows[$otherId]['title']);
    taskLinkAudit($conn, $ctx, $otherId, taskLinkOpposite($choice), null, '#' . $taskId . ' ' . $rows[$taskId]['title']);
}

/** The same link, read from the other task. */
function taskLinkOpposite(string $choice): string
{
    return ['relates' => 'relates', 'duplicates' => 'duplicated', 'duplicated' => 'duplicates', 'cloned_from' => 'cloned_to',
            'cloned_to' => 'cloned_from', 'causes' => 'caused_by', 'caused_by' => 'causes', 'waits_for' => 'blocks', 'blocks' => 'waits_for'][$choice] ?? $choice;
}

/** Remove a link by the key taskLinksFor() gave it (dep:N or link:N); it must involve $taskId. */
function taskLinkRemove(PDO $conn, ActorContext $ctx, int $taskId, string $key): void
{
    if (!preg_match('/^(dep|link):(\d+)$/', $key, $m)) throw new ServiceError('validation', 'invalid_field', 'Unknown link.');
    $table = $m[1] === 'dep' ? 'task_dependencies' : 'task_links';
    $col = $m[1] === 'dep' ? 'depends_on_id' : 'other_task_id';
    $s = $conn->prepare("SELECT task_id, $col AS other FROM $table WHERE id = ?");
    $s->execute([(int)$m[2]]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    if (!$r || ((int)$r['task_id'] !== $taskId && (int)$r['other'] !== $taskId)) throw new ServiceError('not_found', 'not_found', 'Link not found.');
    $otherId = (int)$r['task_id'] === $taskId ? (int)$r['other'] : (int)$r['task_id'];
    if (!analystCanAccessTask($conn, $ctx->actorId, $taskId) || !analystCanAccessTask($conn, $ctx->actorId, $otherId)) throw new ServiceError('not_found', 'not_found', 'Link not found.');
    $conn->prepare("DELETE FROM $table WHERE id = ?")->execute([(int)$m[2]]);
    taskLinkAudit($conn, $ctx, $taskId, 'removed', '#' . $otherId, null);
    taskLinkAudit($conn, $ctx, $otherId, 'removed', '#' . $taskId, null);
}

/** One line in a task's history: field "Link: <kind>". */
function taskLinkAudit(PDO $conn, ActorContext $ctx, int $taskId, string $kind, ?string $old, ?string $new): void
{
    try {
        $conn->prepare("INSERT INTO task_audit (task_id, analyst_id, field_name, old_value, new_value, source, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$taskId, $ctx->actorId ?: null, 'Link: ' . $kind, $old, $new, $ctx->source ?? 'ui']);
    } catch (Throwable $e) {
        error_log('taskLinkAudit: ' . $e->getMessage());
    }
}

/**
 * For the board: per task, whether it waits for an open task and how many other links
 * it has - one query for the visible set. [taskId => ['blocked' => bool, 'links' => int]].
 */
function taskLinkSummary(PDO $conn, array $taskIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $taskIds))));
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    try {
        $s = $conn->prepare("SELECT d.task_id, MAX(COALESCE(st.is_closed, 0) = 0) AS blocked, COUNT(*) AS n
                               FROM task_dependencies d JOIN tasks b ON b.id = d.depends_on_id LEFT JOIN task_statuses st ON st.id = b.status_id
                              WHERE d.task_id IN ($ph) GROUP BY d.task_id");
        $s->execute($ids);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['task_id']] = ['blocked' => (bool)$r['blocked'], 'links' => (int)$r['n']];
        $s = $conn->prepare("SELECT depends_on_id AS id, COUNT(*) AS n FROM task_dependencies WHERE depends_on_id IN ($ph) GROUP BY depends_on_id");
        $s->execute($ids);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { $i = (int)$r['id']; $out[$i] = ['blocked' => $out[$i]['blocked'] ?? false, 'links' => ($out[$i]['links'] ?? 0) + (int)$r['n']]; }
        if (taskLinksReady($conn)) {
            $s = $conn->prepare("SELECT id, SUM(n) AS n FROM (SELECT task_id AS id, COUNT(*) AS n FROM task_links WHERE task_id IN ($ph) GROUP BY task_id
                                  UNION ALL SELECT other_task_id AS id, COUNT(*) AS n FROM task_links WHERE other_task_id IN ($ph) GROUP BY other_task_id) x GROUP BY id");
            $s->execute(array_merge($ids, $ids));
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { $i = (int)$r['id']; $out[$i] = ['blocked' => $out[$i]['blocked'] ?? false, 'links' => ($out[$i]['links'] ?? 0) + (int)$r['n']]; }
        }
    } catch (Throwable $e) {
        error_log('taskLinkSummary: ' . $e->getMessage());
    }
    return $out;
}
