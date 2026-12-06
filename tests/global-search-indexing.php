<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search: tasks, changes, problems, contracts and projects in the corpus.
 *
 * Part 1 pins the indexer itself (includes/search/records.php): one corpus row
 * per record, every text field in the body as plain text, NULL company read as
 * the Default company, re-indexing in place, a vanished record taking its row
 * with it. Part 2 pins that every write path keeps the row current.
 *
 * Fixtures are ZZgs-prefixed and deleted by id in finally.
 *
 *   php tests/global-search-indexing.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/search/records.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}
/** The corpus row for one record, or null. */
function corpusRow(PDO $conn, string $type, int $id): ?array {
    $st = $conn->prepare("SELECT * FROM search_documents WHERE source_type = ? AND source_id = ?");
    $st->execute([$type, $id]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return $rows ? $rows[0] + ['_count' => count($rows)] : null;
}

$analystId = (int)$conn->query("SELECT MIN(id) FROM analysts")->fetchColumn();
$tenant    = (int)$conn->query("SELECT MAX(id) FROM tenants")->fetchColumn();
$made = ['tasks' => [], 'changes' => [], 'problems' => [], 'contracts' => [], 'projects' => []];

try {
    echo "Part 1 - the indexer\n";

    $conn->prepare("INSERT INTO tasks (title, description, created_by_id, tenant_id) VALUES (?,?,?,NULL)")
         ->execute(['ZZgs task one', '<p>zzgsquartz in a task</p>', $analystId]);
    $taskId = (int)$conn->lastInsertId(); $made['tasks'][] = $taskId;

    $conn->prepare("INSERT INTO changes (title, description, test_plan, pir_follow_up, tenant_id) VALUES (?,?,?,?,?)")
         ->execute(['ZZgs change one', 'zzgs desc', '<p>alpha</p>', 'beta', $tenant]);
    $changeId = (int)$conn->lastInsertId(); $made['changes'][] = $changeId;

    $conn->prepare("INSERT INTO problems (title, root_cause, workaround) VALUES (?,?,?)")
         ->execute(['ZZgs problem one', 'zzgs root', 'zzgs workaround']);
    $problemId = (int)$conn->lastInsertId(); $made['problems'][] = $problemId;

    $conn->prepare("INSERT INTO contracts (contract_number, title, description) VALUES (?,?,?)")
         ->execute(['ZZGS-1', 'ZZgs contract one', 'zzgs contract text']);
    $contractId = (int)$conn->lastInsertId(); $made['contracts'][] = $contractId;

    $conn->prepare("INSERT INTO projects (name, summary, goal, tenant_id) VALUES (?,?,?,?)")
         ->execute(['ZZgs project one', 'zzgs summary', 'zzgs goal', $tenant]);
    $projectId = (int)$conn->lastInsertId(); $made['projects'][] = $projectId;

    $ids = ['task' => $taskId, 'change' => $changeId, 'problem' => $problemId, 'contract' => $contractId, 'project' => $projectId];
    foreach ($ids as $type => $id) searchIndexRecord($conn, $type, $id);

    // index_creates_one_row_per_record
    foreach ($ids as $type => $id) {
        $row = corpusRow($conn, $type, $id);
        check("index_creates_one_row_per_record: $type", $row ? [(int)$row['_count'], $row['source_type']] : null, [1, $type]);
    }
    check('title is the record title (project uses name)', corpusRow($conn, 'project', $projectId)['title'] ?? null, 'ZZgs project one');

    // body_concatenates_all_fields_as_plain_text
    $body = (string)(corpusRow($conn, 'change', $changeId)['body'] ?? '');
    check('body_concatenates_all_fields_as_plain_text: alpha', str_contains($body, 'alpha'), true);
    check('body_concatenates_all_fields_as_plain_text: beta', str_contains($body, 'beta'), true);
    check('body_concatenates_all_fields_as_plain_text: no tags', str_contains($body, '<p>'), false);

    // null_company_is_default_scope
    $t = corpusRow($conn, 'task', $taskId);
    check('null_company_is_default_scope: task', [$t['tenant_id'], $t['tenant_scope']], [null, 'default']);
    $c = corpusRow($conn, 'change', $changeId);
    check('company record is company scope', [(int)$c['tenant_id'], $c['tenant_scope']], [$tenant, 'company']);

    // reindex_updates_in_place
    $conn->prepare("UPDATE tasks SET title = 'ZZgs task renamed' WHERE id = ?")->execute([$taskId]);
    searchIndexRecord($conn, 'task', $taskId);
    $t = corpusRow($conn, 'task', $taskId);
    check('reindex_updates_in_place', [(int)$t['_count'], $t['title']], [1, 'ZZgs task renamed']);

    // missing_record_removes_row
    $conn->prepare("DELETE FROM problems WHERE id = ?")->execute([$problemId]);
    check('missing_record_removes_row: returns false', searchIndexRecord($conn, 'problem', $problemId), false);
    check('missing_record_removes_row: row gone', corpusRow($conn, 'problem', $problemId), null);

    // safe_wrapper_never_throws
    $threw = false;
    try { searchIndexRecordSafe($conn, 'nope', 1); } catch (Throwable) { $threw = true; }
    check('safe_wrapper_never_throws', $threw, false);
    $threw = false;
    try { searchIndexRecord($conn, 'nope', 1); } catch (InvalidArgumentException) { $threw = true; }
    check('unknown type throws from the unsafe call', $threw, true);

    echo "\nPart 2 - every write path keeps the row current\n";
    require_once __DIR__ . '/../includes/service_context.php';
    require_once __DIR__ . '/../includes/tenancy.php';
    foreach (['tasks', 'changes', 'problems', 'contracts', 'projects'] as $svc) {
        require_once __DIR__ . '/../includes/services/' . $svc . '.php';
    }
    $ctx = new ActorContext($analystId, null, 'ui', 'en', 'ZZgs tester');
    $default = getDefaultTenantId($conn);
    $has = fn(string $type, int $id) => corpusRow($conn, $type, $id) !== null;
    $title = fn(string $type, int $id) => corpusRow($conn, $type, $id)['title'] ?? null;

    // Tasks
    $tid = TasksService::saveTask($conn, $ctx, ['title' => 'ZZgs svc task'])['id']; $made['tasks'][] = $tid;
    check('service_create_indexes: task', $has('task', $tid), true);
    TasksService::saveTask($conn, $ctx, ['id' => $tid, 'title' => 'ZZgs svc task 2']);
    check('service_update_reindexes: task', $title('task', $tid), 'ZZgs svc task 2');
    // Cloning creates the copy and its subtasks without going through saveTask().
    $sub = TasksService::saveTask($conn, $ctx, ['title' => 'ZZgs svc subtask', 'parent_task_id' => $tid])['id']; $made['tasks'][] = $sub;
    $clone = TasksService::cloneTask($conn, $ctx, $tid)['id']; $made['tasks'][] = $clone;
    $cloneSubs = array_map('intval', $conn->query("SELECT id FROM tasks WHERE parent_task_id = " . (int)$clone)->fetchAll(PDO::FETCH_COLUMN));
    foreach ($cloneSubs as $cs) $made['tasks'][] = $cs;
    check('clone_indexes_the_copy', $has('task', $clone), true);
    check('...and its subtasks', [count($cloneSubs), count(array_filter($cloneSubs, fn($id) => $has('task', $id)))], [1, 1]);
    TasksService::deleteTask($conn, $ctx, $tid);
    check('service_delete_unindexes: task', $has('task', $tid), false);

    // Changes
    $cid = ChangesService::createChange($conn, $ctx, $default, ['title' => 'ZZgs svc change']); $made['changes'][] = $cid;
    check('service_create_indexes: change', $has('change', $cid), true);
    ChangesService::updateChange($conn, $ctx, $cid, ['title' => 'ZZgs svc change 2']);
    check('service_update_reindexes: change', $title('change', $cid), 'ZZgs svc change 2');
    if ($tenant !== $default) {
        ChangesService::moveToCompany($conn, $ctx, $cid, $tenant);
        check('move_company_updates_tenant: change', (int)(corpusRow($conn, 'change', $cid)['tenant_id'] ?? 0), $tenant);
    } else {
        echo "  skip move_company_updates_tenant (single-company install)\n";
    }
    ChangesService::deleteChange($conn, $ctx, $cid);
    check('service_delete_unindexes: change', $has('change', $cid), false);

    // Problems
    $pid = ProblemsService::createProblem($conn, $ctx, $default, ['title' => 'ZZgs svc problem']); $made['problems'][] = $pid;
    check('service_create_indexes: problem', $has('problem', $pid), true);
    ProblemsService::updateProblem($conn, $ctx, $pid, ['title' => 'ZZgs svc problem 2']);
    check('service_update_reindexes: problem', $title('problem', $pid), 'ZZgs svc problem 2');
    ProblemsService::deleteProblem($conn, $ctx, $pid);
    check('service_delete_unindexes: problem', $has('problem', $pid), false);

    // Contracts
    $kid = ContractsService::saveContract($conn, $ctx, ['contract_number' => 'ZZGS-' . bin2hex(random_bytes(3)), 'title' => 'ZZgs svc contract'])['id'];
    $made['contracts'][] = $kid;
    check('service_create_indexes: contract', $has('contract', $kid), true);
    ContractsService::saveContract($conn, $ctx, ['id' => $kid, 'title' => 'ZZgs svc contract 2']);
    check('service_update_reindexes: contract', $title('contract', $kid), 'ZZgs svc contract 2');
    ContractsService::deleteContract($conn, $ctx, $kid);
    check('service_delete_unindexes: contract', $has('contract', $kid), false);

    // Projects
    $jid = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZgs svc project'], null); $made['projects'][] = $jid;
    check('service_create_indexes: project', $has('project', $jid), true);
    ProjectsService::updateProject($conn, $ctx, $jid, ['name' => 'ZZgs svc project 2']);
    check('service_update_reindexes: project', $title('project', $jid), 'ZZgs svc project 2');
    $ptask = ProjectsService::createTaskInProject($conn, $ctx, $jid, null, ['title' => 'ZZgs project task']); $made['tasks'][] = $ptask;
    check('project task is indexed', $has('task', $ptask), true);
    $norm = fn($v) => $v === null ? null : (int)$v;
    $prow = corpusRow($conn, 'task', $ptask);
    check('project_task_corpus_company_matches_the_task',
          $prow === null ? 'no row' : $norm($prow['tenant_id']),
          $norm($conn->query("SELECT tenant_id FROM tasks WHERE id = " . (int)$ptask)->fetchColumn()));
    if ($tenant !== $default) {
        ProjectsService::moveProjectToCompany($conn, $ctx, $jid, $tenant);
        check('move_company_updates_tenant: project', (int)(corpusRow($conn, 'project', $jid)['tenant_id'] ?? 0), $tenant);
    }
    ProjectsService::deleteProject($conn, $ctx, $jid);
    check('service_delete_unindexes: project', $has('project', $jid), false);

    // ticket_move_reindexes_tasks: a task follows its ticket to another company.
    if ($tenant !== $default) {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, created_datetime) VALUES (?, ?, NULL, UTC_TIMESTAMP())")
             ->execute(['ZZGS-' . bin2hex(random_bytes(3)), 'ZZgs ticket']);
        $ticketId = (int)$conn->lastInsertId();
        try {
            $conn->prepare("INSERT INTO tasks (title, created_by_id, ticket_id, tenant_id) VALUES ('ZZgs ticket task', ?, ?, NULL)")
                 ->execute([$analystId, $ticketId]);
            $ttid = (int)$conn->lastInsertId(); $made['tasks'][] = $ttid;
            searchIndexRecord($conn, 'task', $ttid);
            $conn->prepare("UPDATE tickets SET tenant_id = ? WHERE id = ?")->execute([$tenant, $ticketId]);
            ticketsFollowCompanyMove($conn, [$ticketId], $tenant);
            check('ticket_move_reindexes_tasks', (int)(corpusRow($conn, 'task', $ttid)['tenant_id'] ?? 0), $tenant);
        } finally {
            $conn->prepare("DELETE FROM tasks WHERE ticket_id = ?")->execute([$ticketId]);
            $conn->prepare("DELETE FROM search_documents WHERE ticket_id = ?")->execute([$ticketId]);
            $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$ticketId]);
        }
    }

    // recurrence_occurrence_is_indexed: the repeat scheduler writes its own INSERT.
    require_once __DIR__ . '/../includes/services/task_recurrence.php';
    $src = TasksService::saveTask($conn, $ctx, ['title' => 'ZZgs repeating', 'description' => 'zzgs repeat body'])['id'];
    $made['tasks'][] = $src;
    $m = new ReflectionMethod('TaskRecurrence', 'createOccurrence');
    $m->setAccessible(true);
    $occ = $m->invoke(null, $conn, $src, ['copy_description' => 1, 'copy_subtasks' => 0, 'copy_assignee' => 0,
                                          'due_offset_days' => 0, 'start_offset_days' => 0, 'copy_links' => 0, 'copy_tags' => 0, 'copy_attachments' => 0, 'id' => null], gmdate('Y-m-d'));
    if ($occ) {
        $made['tasks'][] = (int)$occ;
        check('recurrence_occurrence_is_indexed', $has('task', (int)$occ), true);
    } else {
        echo "  skip recurrence_occurrence_is_indexed (no open task status configured)\n";
    }

    // index_failure_does_not_fail_save - LAST: the constant cannot be undefined again.
    define('SEARCH_INDEX_FORCE_FAIL', true);
    $fid = TasksService::saveTask($conn, $ctx, ['title' => 'ZZgs forced failure'])['id'];
    $made['tasks'][] = $fid;
    check('index_failure_does_not_fail_save: saved', $fid > 0, true);
    check('index_failure_does_not_fail_save: not indexed', $has('task', $fid), false);
} finally {
    $types = ['tasks' => 'task', 'changes' => 'change', 'problems' => 'problem', 'contracts' => 'contract', 'projects' => 'project'];
    foreach ($made as $table => $ids) {
        foreach ($ids as $id) {
            $conn->prepare("DELETE FROM search_documents WHERE source_type = ? AND source_id = ?")->execute([$types[$table], $id]);
            $conn->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]);
        }
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
