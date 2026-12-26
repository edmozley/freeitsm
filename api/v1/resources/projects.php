<?php
/**
 * FreeITSM REST API v1 — projects resource (3.2.0).
 *
 * Every WRITE goes through ProjectsService / ProjectToolsService, the code the
 * Projects screens use, so a project changed through the API gets the same
 * validation, history rows, workflow events, Calendar entries and alert scan as
 * one changed by a person. The reads and the serialisers live here: the API
 * shape is a public contract, not the screens' shape.
 *
 * THE KEY ACTS AS ITS ANALYST. The module's own rules apply unchanged: who may
 * create a project, who may change one (its team, or everyone - Projects ->
 * Settings), and that only the project manager, the creator or somebody who
 * manages Projects may delete one. A refusal is a 403 with the service's words.
 *
 * COMPANY SCOPE: projects are scoped data. The list is filtered to the key's
 * companies, every by-id route 404s outside them (never 403, so ids cannot be
 * probed), and a new project lands in `company_id` (checked against the key) or
 * the key's default company. Sub-resources (stages, scope items, RAID, budget
 * lines) are reached only through their project, so they inherit its scope.
 *
 * HEALTH IS WORKED OUT, never stored: `health` in a response is the health the
 * portfolio shows (set by hand, or worked out from tasks, dates, targets,
 * tickets and tolerances), with `health_mode` saying which.
 */

require_once dirname(__DIR__, 3) . '/includes/service_context.php';
require_once dirname(__DIR__, 3) . '/includes/services/projects.php';
require_once dirname(__DIR__, 3) . '/includes/services/project_tools.php';
require_once dirname(__DIR__, 3) . '/includes/projects/read.php';
require_once dirname(__DIR__, 3) . '/includes/projects/budget.php';
require_once dirname(__DIR__, 3) . '/includes/projects/numbering.php';   // 6.4.0

// ---------------------------------------------------------------------------
// Shared helpers
// ---------------------------------------------------------------------------

/**
 * The SELECT for projects, with owner and company names, the first active stage and the
 * columns the exceptions are read from.
 */
function apiProjectSelect(PDO $conn): string {
    return "SELECT p.*, a.full_name AS owner_name, tn.name AS company_name,
                   (SELECT s.id FROM project_stages s WHERE s.project_id = p.id AND s.status = 'active' ORDER BY s.position, s.id LIMIT 1) AS active_stage_id,
                   (SELECT s.name FROM project_stages s WHERE s.project_id = p.id AND s.status = 'active' ORDER BY s.position, s.id LIMIT 1) AS active_stage_name,
                   " . projectExceptionColumns($conn) . "
              FROM projects p
         LEFT JOIN analysts a ON a.id = p.owner_analyst_id
         LEFT JOIN tenants tn ON tn.id = p.tenant_id";
}

/**
 * Decorate rows (health, progress, exceptions, budget) the way the portfolio does.
 *
 * @param array $rows  projects rows as apiProjectSelect() loads them
 */
function apiProjectDecorate(PDO $conn, array $rows): array {
    if (!$rows) return [];
    $stats = projectTaskStats($conn, array_map(fn($r) => (int)$r['id'], $rows));
    $cfg = projectHealthConfig($conn);
    // 6.4.0: every row's numbering values in ONE query, not one per project.
    $nv = [];
    if (projectNumberingReady($conn)) {
        $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
        foreach ($conn->query("SELECT project_id, list_id, value_id FROM project_number_values WHERE project_id IN ($ids)")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $nv[(int)$v['project_id']][(int)$v['list_id']] = (int)$v['value_id'];
        }
    }
    return array_map(fn($r) => projectDecorate($r, $stats[(int)$r['id']] ?? [], $cfg) + ['_budget' => $stats[(int)$r['id']]['budget'] ?? null, '_number_values' => $nv[(int)$r['id']] ?? []], $rows);
}

/**
 * Shapes a decorated project row for the API - code, names, company, status, health,
 * dates, tools, progress, active stage, exceptions and budget totals.
 *
 * @param array $p  one project row after apiProjectDecorate() - with shown_health, progress, tools, exceptions and _budget
 */
/** The parent as {id, code, name}, or null - null too when $viewer may not open it. */
function apiProjectParentRef(PDO $conn, array $p, int $viewer): ?array {
    if (empty($p['parent_project_id'])) return null;
    $st = $conn->prepare("SELECT * FROM projects WHERE id = ?");
    $st->execute([(int)$p['parent_project_id']]);
    $parent = $st->fetch(PDO::FETCH_ASSOC);
    if (!$parent || !projectVisibleTo($conn, $viewer, $parent)) return null;
    return ['id' => (int)$parent['id'], 'code' => projectCode((int)$parent['id'], $parent['number'] ?? null), 'name' => $parent['name']];
}

function apiSerializeProject(PDO $conn, array $p, int $viewer = 0): array {
    $rel = fn($id, $name) => $id === null ? null : ['id' => (int)$id, 'name' => $name];
    $b = $p['_budget'] ?? null;
    return [
        'id'              => (int)$p['id'],
        'code'            => projectCode((int)$p['id'], $p['number'] ?? null),
        // 6.4.0 numbering: the issued number (null until issued - then `code` is PRJ-0042),
        // and the value chosen from each numbering list, keyed by list id.
        'number'          => ($p['number'] ?? null) ?: null,
        'number_values'   => (object)($p['_number_values'] ?? projectNumberValuesFor($conn, (int)$p['id'])),
        // 6.4.0 nested projects: the project this one sits inside - {id, code, name}, or null at
        // the top OR when the key's owner may not open the parent (never named to them). Write it
        // as parent_project_id; GET /projects?parent_id=N lists what sits directly inside N.
        'parent'          => apiProjectParentRef($conn, $p, $viewer),
        'name'            => $p['name'],
        'summary'         => $p['summary'],
        'goal'            => $p['goal'],
        'company'         => $rel($p['tenant_id'], $p['company_name'] ?? null),
        'methodology'     => $p['methodology'],
        'status'          => $p['status'],
        'health'          => $p['shown_health'],
        'health_mode'     => $p['health'] === 'auto' ? 'auto' : 'manual',
        'health_note'     => $p['health_note'],
        'priority'        => $p['priority'] ?? 'medium',
        'visibility'      => $p['visibility'] ?? 'everyone',
        // 3.3.0 intake: null = needed no approval; pending | approved | rejected. Decided in the app.
        'approval'        => $p['approval_status'] ?? null,
        'project_manager' => $rel($p['owner_analyst_id'], $p['owner_name'] ?? null),
        // GH #311: the site it is about - {id, name, path} or null. Write it as location_id.
        'location'        => recordLocationRef($conn, !empty($p['location_id']) ? (int)$p['location_id'] : null, isset($p['tenant_id']) && $p['tenant_id'] !== null ? (int)$p['tenant_id'] : null),
        'start_date'      => $p['start_date'],
        'target_end_date' => $p['target_end_date'],
        'actual_end_date' => $p['actual_end_date'],
        'colour'          => $p['colour'],
        'icon'            => $p['icon'],
        'tools'           => array_values($p['tools']),
        'progress'        => [
            'percent'       => (int)$p['progress'],
            'tasks_total'   => (int)$p['task_total'],
            'tasks_done'    => (int)$p['task_done'],
            'tasks_overdue' => (int)$p['task_overdue'],
        ],
        'active_stage'    => $rel($p['active_stage_id'] ?? null, $p['active_stage_name'] ?? null),
        'exceptions'      => array_map(fn($e) => [
            'kind'      => $e['kind'],
            'allowed'   => (int)$e['allowed'],
            'late_days' => isset($e['late']) ? (int)$e['late'] : null,
            'score'     => isset($e['score']) ? (int)$e['score'] : null,
            'over_pct'  => isset($e['over_pct']) ? (int)$e['over_pct'] : null,
        ], $p['exceptions']),
        'budget'          => [
            'currency' => projectCurrencyOf($conn, $p),
            'planned'  => $b ? round((float)$b['planned'], 2) : 0.0,
            'actual'   => $b ? round((float)$b['actual'], 2) : 0.0,
            'forecast' => $b ? round((float)($b['forecast'] ?? $b['actual']), 2) : 0.0,   // 3.3.0
        ],
        'created_at'      => apiIsoDate($p['created_datetime']),
        'updated_at'      => apiIsoDate($p['updated_datetime']),
        'closed_at'       => apiIsoDate($p['closed_datetime']),
    ];
}

/**
 * The by-id gate: existence + company scope, both failing as 404.
 *
 * @param int $id  the projects id
 */
function apiLoadProject(PDO $conn, array $apiKey, int $id): array {
    $st = $conn->prepare(apiProjectSelect($conn) . " WHERE p.id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    require_once dirname(__DIR__, 3) . '/includes/projects/visibility.php';
    if (!$row || !apiKeyCanAccessTenantRow($conn, $apiKey, 'projects', $id) || !projectVisibleTo($conn, (int)($apiKey['analyst_id'] ?? 0), $row)) {
        apiError(404, 'not_found', 'Project not found.');
    }
    return apiProjectDecorate($conn, [$row])[0];
}

/** The ActorContext an API key acts as, for the Projects services. */
function apiProjectCtx(array $apiKey): ActorContext {
    return ActorContext::fromApiKey($apiKey);
}

/**
 * Run a service call; a ServiceError becomes the API's error body.
 *
 * @param callable $fn  the service call to run, taking no arguments; its return value is passed back
 */
function apiProjectTry(callable $fn) {
    try {
        return $fn();
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    return null;
}

/** Only the fields the service accepts, so a body cannot reach a column it should not. */
function apiProjectFields(array $body): array {
    // number_values (6.4.0): {list_id: value_id} - ProjectsService checks each belongs to its list.
    return array_intersect_key($body, ProjectsService::fieldMap() + ['project_manager_id' => true, 'number_values' => true]);
}

// ---------------------------------------------------------------------------
// GET /projects
// ---------------------------------------------------------------------------
function apiProjectsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $where = ['1=1'];
    $args = [];
    if (isset($_GET['status']) && $_GET['status'] !== '') {
        $statuses = array_filter(array_map('trim', explode(',', (string)$_GET['status'])));
        foreach ($statuses as $s) if (!in_array($s, projectStatuses(), true)) apiError(400, 'invalid_parameter', 'Unknown status. One of: ' . implode(', ', projectStatuses()));
        $where[] = 'p.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        array_push($args, ...$statuses);
    }
    if (isset($_GET['methodology']) && $_GET['methodology'] !== '') {
        if (!isset(projectMethodologies()[$_GET['methodology']])) apiError(400, 'invalid_parameter', 'Unknown methodology. One of: ' . implode(', ', array_keys(projectMethodologies())));
        $where[] = 'p.methodology = ?'; $args[] = $_GET['methodology'];
    }
    if (isset($_GET['project_manager_id']) && $_GET['project_manager_id'] !== '') {
        $where[] = 'p.owner_analyst_id = ?'; $args[] = (int)$_GET['project_manager_id'];
    }
    if (isset($_GET['q']) && trim($_GET['q']) !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($_GET['q'])) . '%';
        $where[] = '(p.name LIKE ? OR p.summary LIKE ? OR p.goal LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    if (isset($_GET['company_id']) && $_GET['company_id'] !== '') {
        $cid = (int)$_GET['company_id'];
        if (!apiKeyCanAccessTenant($conn, $apiKey, $cid)) apiError(403, 'forbidden', 'This key cannot access that company.');
        $where[] = ($cid === getDefaultTenantId($conn)) ? '(p.tenant_id = ? OR p.tenant_id IS NULL)' : 'p.tenant_id = ?';
        $args[] = $cid;
    }
    // 6.4.0 nested projects: ?parent_id=N - what sits directly inside N (still only what this key may see).
    if (isset($_GET['parent_id']) && $_GET['parent_id'] !== '') {
        $where[] = 'p.parent_project_id = ?'; $args[] = (int)$_GET['parent_id'];
    }
    $health = null;
    // 6.4.0: ?code= finds one project by its PRJ- code or its issued number.
    if (isset($_GET['code']) && trim((string)$_GET['code']) !== '') {
        $where[] = 'p.id = ?'; $args[] = projectIdFromRef($conn, (string)$_GET['code']) ?? 0;
    }
    if (isset($_GET['health']) && $_GET['health'] !== '') {
        $health = array_filter(array_map('trim', explode(',', (string)$_GET['health'])));
        foreach ($health as $h) if (!in_array($h, ['green', 'amber', 'red'], true)) apiError(400, 'invalid_parameter', 'Unknown health. One of: green, amber, red');
    }
    $sortable = ['name' => 'p.name', 'target_end_date' => 'p.target_end_date', 'start_date' => 'p.start_date', 'created_at' => 'p.created_datetime', 'updated_at' => 'p.updated_datetime', 'id' => 'p.id'];
    $sortParam = trim($_GET['sort'] ?? 'target_end_date');
    $desc = strncmp($sortParam, '-', 1) === 0;
    $sortKey = ltrim($sortParam, '-');
    if (!isset($sortable[$sortKey])) apiError(400, 'invalid_parameter', "Unknown sort field '{$sortKey}'. Sortable: " . implode(', ', array_keys($sortable)));
    $orderSql = $sortable[$sortKey] . ' IS NULL, ' . $sortable[$sortKey] . ($desc ? ' DESC' : ' ASC') . ', p.id';

    [$scopeSql, $scopeArgs] = apiKeyTenantFilter($conn, $apiKey, 'p');
    // Members-only projects (3.3.0), as the key's analyst.
    require_once dirname(__DIR__, 3) . '/includes/projects/visibility.php';
    [$vSql, $vArgs] = projectVisibleSql($conn, (int)($apiKey['analyst_id'] ?? 0), 'p');
    $scopeSql .= $vSql; $scopeArgs = array_merge($scopeArgs, $vArgs);
    $whereSql = implode(' AND ', $where) . $scopeSql;
    $args = array_merge($args, $scopeArgs);
    [$page, $perPage, $offset] = apiPagination();

    if ($health === null) {
        $count = $conn->prepare("SELECT COUNT(*) FROM projects p WHERE $whereSql");
        $count->execute($args);
        $total = (int)$count->fetchColumn();
        $st = $conn->prepare(apiProjectSelect($conn) . " WHERE $whereSql ORDER BY $orderSql LIMIT $perPage OFFSET $offset");
        $st->execute($args);
        $rows = apiProjectDecorate($conn, $st->fetchAll(PDO::FETCH_ASSOC));
    } else {
        // Health is worked out, not stored: filter after decorating, then page.
        $st = $conn->prepare(apiProjectSelect($conn) . " WHERE $whereSql ORDER BY $orderSql LIMIT 2000");
        $st->execute($args);
        $all = array_values(array_filter(apiProjectDecorate($conn, $st->fetchAll(PDO::FETCH_ASSOC)), fn($p) => in_array($p['shown_health'], $health, true)));
        $total = count($all);
        $rows = array_slice($all, $offset, $perPage);
    }
    apiRespond(array_map(fn($p) => apiSerializeProject($conn, $p, (int)($apiKey['analyst_id'] ?? 0)), $rows), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int)ceil($total / max(1, $perPage)),
    ]);
}

// ---------------------------------------------------------------------------
// GET /projects/{id}
// ---------------------------------------------------------------------------
function apiProjectsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiRespond(apiSerializeProject($conn, apiLoadProject($conn, $apiKey, (int)$params[0]), (int)($apiKey['analyst_id'] ?? 0)));
}

// ---------------------------------------------------------------------------
// POST /projects  (optionally {template: "builtin:office_move" | "saved:12"})
// ---------------------------------------------------------------------------
function apiProjectsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    if (isset($body['company_id']) && $body['company_id'] !== '' && $body['company_id'] !== null) {
        $tenantId = (int)$body['company_id'];
        if (!getTenantById($conn, $tenantId)) apiError(422, 'invalid_field', "Unknown company id: {$tenantId}");
        if (!apiKeyCanAccessTenant($conn, $apiKey, $tenantId)) apiError(403, 'forbidden', 'This key cannot create projects for that company.');
    } else {
        $tenantId = apiKeyDefaultTenantId($conn, $apiKey);
    }
    $template = trim((string)($body['template'] ?? ''));
    $in = apiProjectFields($body);
    if (array_key_exists('project_manager_id', $in)) { $in['owner_analyst_id'] = $in['project_manager_id']; unset($in['project_manager_id']); }
    $id = apiProjectTry(function () use ($conn, $apiKey, $in, $tenantId, $template) {
        if ($template !== '') {
            require_once dirname(__DIR__, 3) . '/includes/services/project_templates.php';
            return ProjectTemplatesService::createFromTemplate($conn, apiProjectCtx($apiKey), $template, $in, $tenantId);
        }
        return ProjectsService::createProject($conn, apiProjectCtx($apiKey), $in, $tenantId);
    });
    apiRespond(apiSerializeProject($conn, apiLoadProject($conn, $apiKey, (int)$id), (int)($apiKey['analyst_id'] ?? 0)), 201);
}

// ---------------------------------------------------------------------------
// PATCH /projects/{id}
// ---------------------------------------------------------------------------
function apiProjectsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    $row = apiLoadProject($conn, $apiKey, $id);
    // GH #370: company_id is create-only. It used to be ignored without a word, so the
    // call looked as if it had worked; a different company is now a 422 that names the
    // endpoint which does move it. The company it is already in is accepted.
    if (isset($body['company_id']) && $body['company_id'] !== '' && $body['company_id'] !== null && isMultiTenant($conn)) {
        $current = ($row['tenant_id'] ?? null) === null ? (int)getDefaultTenantId($conn) : (int)$row['tenant_id'];
        if ((int)$body['company_id'] !== $current) {
            apiError(422, 'invalid_field', "'company_id' cannot be changed with PATCH. Use POST /projects/{$id}/move-to-company.");
        }
    }
    $in = apiProjectFields($body);
    if (array_key_exists('project_manager_id', $in)) { $in['owner_analyst_id'] = $in['project_manager_id']; unset($in['project_manager_id']); }
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    apiProjectTry(fn() => ProjectsService::updateProject($conn, apiProjectCtx($apiKey), $id, $in));
    apiRespond(apiSerializeProject($conn, apiLoadProject($conn, $apiKey, $id), (int)($apiKey['analyst_id'] ?? 0)));
}

// ---------------------------------------------------------------------------
// DELETE /projects/{id}  - its tasks are detached, never deleted
// ---------------------------------------------------------------------------
function apiProjectsDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    apiLoadProject($conn, $apiKey, $id);
    $r = apiProjectTry(fn() => ProjectsService::deleteProject($conn, apiProjectCtx($apiKey), $id));
    apiRespond(['id' => $params[0], 'deleted' => true, 'tasks_detached' => (int)$r['tasks_detached']]);
}

// ---------------------------------------------------------------------------
// POST /projects/{id}/move-to-company  {company_id}  (GH #370)
// The project, its tasks and their subtasks. Refused (422, saying what is in the
// way) when the project manager, a member or a linked ticket/change does not fit
// the target company; a company outside the key's list is 403.
// ---------------------------------------------------------------------------
function apiProjectsMoveToCompany(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    apiLoadProject($conn, $apiKey, $id);
    if (!isset($body['company_id']) || $body['company_id'] === '' || $body['company_id'] === null) apiError(422, 'missing_field', "'company_id' is required.");
    $target = (int)$body['company_id'];
    if (!getTenantById($conn, $target)) apiError(422, 'invalid_field', "Unknown company id: {$target}");
    if (!apiKeyCanAccessTenant($conn, $apiKey, $target)) apiError(403, 'forbidden', 'This API key is not scoped to that company.');
    $r = apiProjectTry(fn() => ProjectsService::moveProjectToCompany($conn, apiProjectCtx($apiKey), $id, $target));
    apiRespond(['project' => apiSerializeProject($conn, apiLoadProject($conn, $apiKey, $id), (int)($apiKey['analyst_id'] ?? 0)),
                'moved_tasks' => (int)$r['moved_tasks'], 'location_cleared' => (bool)$r['location_cleared']]);
}

// ---------------------------------------------------------------------------
// Stages (phases / stages / sprints)
// ---------------------------------------------------------------------------
// @param array $s  a project_stages row as apiProjectStages() loads it, with task_total and task_done
function apiSerializeProjectStage(array $s): array {
    return [
        'id'          => (int)$s['id'],
        'kind'        => $s['kind'],
        'name'        => $s['name'],
        'goal'        => $s['goal'],
        'status'      => $s['status'],
        'position'    => (int)$s['position'],
        'start_date'  => $s['start_date'],
        'end_date'    => $s['end_date'],
        'tasks_total' => isset($s['task_total']) ? (int)$s['task_total'] : 0,
        'tasks_done'  => isset($s['task_done']) ? (int)$s['task_done'] : 0,
        'gate'        => $s['gate_decision'] === null ? null : [
            'decision'   => $s['gate_decision'],
            'notes'      => $s['gate_notes'],
            'decided_by' => $s['gate_decided_by'] === null ? null : (int)$s['gate_decided_by'],
            'decided_at' => apiIsoDate($s['gate_decided_datetime']),
        ],
    ];
}

/**
 * Every stage of a project in order, each with its count of top-level tasks and how many
 * of those are closed.
 */
function apiProjectStages(PDO $conn, int $projectId): array {
    $s = $conn->prepare("SELECT s.*,
                                (SELECT COUNT(*) FROM tasks t WHERE t.project_stage_id = s.id AND t.parent_task_id IS NULL) AS task_total,
                                (SELECT COUNT(*) FROM tasks t JOIN task_statuses ts ON ts.id = t.status_id
                                  WHERE t.project_stage_id = s.id AND t.parent_task_id IS NULL AND ts.is_closed = 1) AS task_done
                           FROM project_stages s WHERE s.project_id = ? ORDER BY s.position, s.id");
    $s->execute([$projectId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * One stage of a project (apiProjectStages), or answers 404 and stops.
 *
 * @param int $stageId  the project_stages id, which must belong to the project
 */
function apiProjectStage(PDO $conn, int $projectId, int $stageId): array {
    foreach (apiProjectStages($conn, $projectId) as $s) if ((int)$s['id'] === $stageId) return $s;
    apiError(404, 'not_found', 'Stage not found.');
    return [];
}

/** GET /projects/{id}/stages - the project's stages in order. */
function apiProjectStagesList(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    apiRespond(array_map('apiSerializeProjectStage', apiProjectStages($conn, $pid)));
}

/**
 * POST /projects/{id}/stages - adds a stage (name, goal, dates, status) through
 * ProjectsService and returns it.
 */
function apiProjectStagesCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    unset($body['id']);
    $id = apiProjectTry(fn() => ProjectsService::saveStage($conn, apiProjectCtx($apiKey), $pid, array_intersect_key($body, array_flip(['name', 'goal', 'start_date', 'end_date', 'status']))));
    apiRespond(apiSerializeProjectStage(apiProjectStage($conn, $pid, (int)$id)), 201);
}

/**
 * PATCH /projects/{id}/stages/{stageId} - updates the stage fields sent through
 * ProjectsService and returns the stage.
 */
function apiProjectStagesUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $sid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectStage($conn, $pid, $sid);
    $in = array_intersect_key($body, array_flip(['name', 'goal', 'start_date', 'end_date', 'status']));
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    apiProjectTry(fn() => ProjectsService::saveStage($conn, apiProjectCtx($apiKey), $pid, $in + ['id' => $sid]));
    apiRespond(apiSerializeProjectStage(apiProjectStage($conn, $pid, $sid)));
}

/** DELETE /projects/{id}/stages/{stageId} - deletes a stage through ProjectsService. */
function apiProjectStagesDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $sid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectStage($conn, $pid, $sid);
    apiProjectTry(fn() => ProjectsService::deleteStage($conn, apiProjectCtx($apiKey), $pid, $sid));
    apiRespond(['id' => $params[1], 'deleted' => true]);
}

/** POST /projects/{id}/stages/{sid}/gate  {decision: go|go_with_conditions|stop, notes?} */
function apiProjectStagesGate(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $sid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectStage($conn, $pid, $sid);
    $r = apiProjectTry(fn() => ProjectToolsService::decideGate($conn, apiProjectCtx($apiKey), $pid, $sid, (string)($body['decision'] ?? ''), $body['notes'] ?? null));
    apiRespond(['stage' => apiSerializeProjectStage(apiProjectStage($conn, $pid, $sid)), 'closed' => (bool)$r['closed'], 'next_stage' => $r['next']]);
}

// ---------------------------------------------------------------------------
// Scope items (deliverables, with MoSCoW)
// ---------------------------------------------------------------------------
// @param array $i  a scope item row as ProjectToolsService::items() returns it, with stage_name
/**
 * One scope item for the API. contributes_to (GH #592): the ids of the objectives, in projects above,
 * it contributes to - only those in projects the key's analyst may see.
 */
function apiSerializeProjectItem(array $i, ?int $analystId = null): array {
    static $up = [];
    $pid = (int)($i['project_id'] ?? 0);
    if ($analystId !== null && $pid > 0 && !isset($up[$pid])) {
        require_once __DIR__ . '/../../../includes/projects/alignment.php';
        $up[$pid] = (array)projectAlignment(connectToDatabase(), $analystId, $pid)['contributes'];
    }
    return [
        'id'                  => (int)$i['id'],
        'title'               => $i['title'],
        'description'         => $i['description'],
        'acceptance_criteria' => $i['acceptance_criteria'],
        'moscow'              => $i['moscow'],
        'status'              => $i['status'],
        'stage'               => $i['stage_id'] === null ? null : ['id' => (int)$i['stage_id'], 'name' => $i['stage_name'] ?? null],
        'position'            => (int)$i['position'],
        'created_at'          => apiIsoDate($i['created_datetime']),
        'updated_at'          => apiIsoDate($i['updated_datetime']),
        'contributes_to'      => $analystId !== null ? array_map(fn($o) => (int)$o['id'], $up[$pid][(int)$i['id']] ?? []) : [],
    ];
}

/**
 * One scope item of a project, or answers 404 and stops.
 *
 * @param int $pid  the projects id
 * @param int $itemId  the scope item id, which must belong to that project
 */
function apiProjectItem(PDO $conn, int $pid, int $itemId): array {
    foreach (ProjectToolsService::items($conn, $pid) as $i) if ((int)$i['id'] === $itemId) return $i;
    apiError(404, 'not_found', 'Scope item not found.');
    return [];
}

const API_PROJECT_ITEM_FIELDS = ['title', 'description', 'acceptance_criteria', 'moscow', 'status', 'stage_id', 'contributes_to'];   // contributes_to: GH #592

/** GET /projects/{id}/items - the project's scope items. */
function apiProjectItemsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    apiRespond(array_map(fn($i) => apiSerializeProjectItem($i, apiProjectCtx($apiKey)->actorId), ProjectToolsService::items($conn, $pid)));
}

/** POST /projects/{id}/items - adds a scope item through ProjectToolsService and returns it. */
function apiProjectItemsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    $id = apiProjectTry(fn() => ProjectToolsService::saveItem($conn, apiProjectCtx($apiKey), $pid, array_intersect_key($body, array_flip(API_PROJECT_ITEM_FIELDS))));
    apiRespond(apiSerializeProjectItem(apiProjectItem($conn, $pid, (int)$id), apiProjectCtx($apiKey)->actorId), 201);
}

/**
 * PATCH /projects/{id}/items/{itemId} - updates the scope item fields sent through
 * ProjectToolsService and returns the item.
 */
function apiProjectItemsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $iid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectItem($conn, $pid, $iid);
    $in = array_intersect_key($body, array_flip(API_PROJECT_ITEM_FIELDS));
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    apiProjectTry(fn() => ProjectToolsService::saveItem($conn, apiProjectCtx($apiKey), $pid, $in + ['id' => $iid]));
    apiRespond(apiSerializeProjectItem(apiProjectItem($conn, $pid, $iid), apiProjectCtx($apiKey)->actorId));
}

/** DELETE /projects/{id}/items/{itemId} - deletes a scope item through ProjectToolsService. */
function apiProjectItemsDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $iid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectItem($conn, $pid, $iid);
    apiProjectTry(fn() => ProjectToolsService::deleteItem($conn, apiProjectCtx($apiKey), $pid, $iid));
    apiRespond(['id' => $params[1], 'deleted' => true]);
}

// ---------------------------------------------------------------------------
// RAID log
// ---------------------------------------------------------------------------
// @param array $r  a RAID row as ProjectToolsService::raid() returns it, with owner, ticket, escalation and actions
function apiSerializeProjectRaid(array $r): array {
    return [
        'id'            => (int)$r['id'],
        'type'          => $r['type'],
        'title'         => $r['title'],
        'description'   => $r['description'],
        'status'        => $r['status'],
        'probability'   => $r['probability'] === null ? null : (int)$r['probability'],
        'impact'        => $r['impact'] === null ? null : (int)$r['impact'],
        'score'         => $r['score'] === null ? null : (int)$r['score'],
        'response'      => $r['response'],
        'response_plan' => $r['response_plan'],
        'owner'         => $r['owner_analyst_id'] === null ? null : ['id' => (int)$r['owner_analyst_id'], 'name' => $r['owner_name']],
        'due_date'      => $r['due_date'],
        'ticket'        => $r['ticket_id'] === null ? null : ['id' => (int)$r['ticket_id'], 'number' => $r['ticket_number'] ?? null, 'subject' => $r['ticket_subject'] ?? null],
        'raised_at'     => apiIsoDate($r['raised_datetime']),
        'updated_at'    => apiIsoDate($r['updated_datetime']),
        'closed_at'     => apiIsoDate($r['closed_datetime']),
        // 3.3.0: escalation, the decision log, follow-up actions.
        'escalation'    => empty($r['escalated_datetime']) ? null : ['at' => apiIsoDate($r['escalated_datetime']), 'by' => $r['escalated_by_id'] === null ? null : ['id' => (int)$r['escalated_by_id'], 'name' => $r['escalated_by_name'] ?? null], 'note' => $r['escalation_note']],
        'decided_by'    => $r['decided_by'] ?? null,
        'decided_date'  => $r['decided_date'] ?? null,
        'rationale'     => $r['rationale'] ?? null,
        'actions'       => array_map(fn($a) => ['task_id' => $a['id'], 'title' => $a['title'], 'done' => $a['is_closed'], 'due_date' => $a['due_date'], 'assignee' => $a['assignee_name']], $r['actions'] ?? []),
    ];
}

/**
 * One RAID entry of a project, or answers 404 and stops.
 *
 * @param int $pid  the projects id
 * @param int $rid  the RAID entry id, which must belong to that project
 */
function apiProjectRaidRow(PDO $conn, int $pid, int $rid): array {
    foreach (ProjectToolsService::raid($conn, $pid) as $r) if ((int)$r['id'] === $rid) return $r;
    apiError(404, 'not_found', 'RAID entry not found.');
    return [];
}

const API_PROJECT_RAID_FIELDS = ['type', 'title', 'description', 'status', 'probability', 'impact', 'response', 'response_plan', 'owner_analyst_id', 'due_date', 'ticket_id', 'decided_by', 'decided_date', 'rationale'];

/**
 * GET /projects/{id}/raid - the project's RAID log (risks, assumptions, issues,
 * dependencies, decisions and lessons), optionally filtered by ?type= and ?status=.
 */
function apiProjectRaidList(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    $rows = ProjectToolsService::raid($conn, $pid);
    if (isset($_GET['type']) && $_GET['type'] !== '') $rows = array_filter($rows, fn($r) => $r['type'] === $_GET['type']);
    if (isset($_GET['status']) && $_GET['status'] !== '') $rows = array_filter($rows, fn($r) => $r['status'] === $_GET['status']);
    apiRespond(array_values(array_map('apiSerializeProjectRaid', $rows)));
}

/** POST /projects/{id}/raid - adds a RAID entry through ProjectToolsService and returns it. */
function apiProjectRaidCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    $id = apiProjectTry(fn() => ProjectToolsService::saveRaid($conn, apiProjectCtx($apiKey), $pid, array_intersect_key($body, array_flip(API_PROJECT_RAID_FIELDS))));
    apiRespond(apiSerializeProjectRaid(apiProjectRaidRow($conn, $pid, (int)$id)), 201);
}

/**
 * PATCH /projects/{id}/raid/{entryId} - updates the RAID entry fields sent through
 * ProjectToolsService and returns the entry.
 */
function apiProjectRaidUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $rid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectRaidRow($conn, $pid, $rid);
    $in = array_intersect_key($body, array_flip(API_PROJECT_RAID_FIELDS));
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    apiProjectTry(fn() => ProjectToolsService::saveRaid($conn, apiProjectCtx($apiKey), $pid, $in + ['id' => $rid]));
    apiRespond(apiSerializeProjectRaid(apiProjectRaidRow($conn, $pid, $rid)));
}

/** DELETE /projects/{id}/raid/{entryId} - deletes a RAID entry through ProjectToolsService. */
function apiProjectRaidDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $rid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectRaidRow($conn, $pid, $rid);
    apiProjectTry(fn() => ProjectToolsService::deleteRaid($conn, apiProjectCtx($apiKey), $pid, $rid));
    apiRespond(['id' => $params[1], 'deleted' => true]);
}

// ---------------------------------------------------------------------------
// Budget
// ---------------------------------------------------------------------------
/**
 * One income line for the API (#282 slice 4).
 *
 * @param array $l  one entry of projectIncome()'s lines
 */
function apiSerializeIncomeLine(array $l): array {
    return [
        'id' => $l['id'], 'title' => $l['title'], 'planned' => $l['planned'], 'received' => $l['received'],
        'planned_date' => $l['planned_date'], 'received_date' => $l['received_date'], 'notes' => $l['notes'],
        'account' => $l['account'] === null ? null : apiAccountRef($l['account']),
    ];
}

/**
 * One income line of a project, or 404.
 *
 * @param int $projectId  the project
 * @param int $lineId  the income line, which must belong to it
 */
function apiProjectIncomeLine(PDO $conn, int $projectId, int $lineId): array {
    require_once dirname(__DIR__, 3) . '/includes/projects/accounts.php';
    foreach (projectIncome($conn, $projectId)['lines'] as $l) if ($l['id'] === $lineId) return $l;
    apiError(404, 'not_found', 'Income line not found.');
    return [];
}

/** POST /projects/{id}/income-lines - adds an income line (#282 slice 4). */
function apiProjectIncomeLinesCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    $in = array_intersect_key($body, array_flip(['title', 'planned', 'received', 'planned_date', 'received_date', 'account_id', 'notes']));
    $id = apiProjectTry(fn() => ProjectToolsService::saveIncomeLine($conn, apiProjectCtx($apiKey), $pid, $in));
    apiRespond(apiSerializeIncomeLine(apiProjectIncomeLine($conn, $pid, (int)$id)), 201);
}

/** PATCH /projects/{id}/income-lines/{lineId} - changes an income line; fields left out keep their values. */
function apiProjectIncomeLinesUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $lid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    $cur = apiProjectIncomeLine($conn, $pid, $lid);
    $in = array_intersect_key($body, array_flip(['title', 'planned', 'received', 'planned_date', 'received_date', 'account_id', 'notes']));
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    $merged = $in + ['title' => $cur['title'], 'planned' => $cur['planned'], 'received' => $cur['received'], 'planned_date' => $cur['planned_date'],
        'received_date' => $cur['received_date'], 'account_id' => $cur['account']['id'] ?? null, 'notes' => $cur['notes']];
    apiProjectTry(fn() => ProjectToolsService::saveIncomeLine($conn, apiProjectCtx($apiKey), $pid, $merged + ['id' => $lid]));
    apiRespond(apiSerializeIncomeLine(apiProjectIncomeLine($conn, $pid, $lid)));
}

/** DELETE /projects/{id}/income-lines/{lineId} */
function apiProjectIncomeLinesDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $lid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    apiProjectIncomeLine($conn, $pid, $lid);
    apiProjectTry(fn() => ProjectToolsService::deleteIncomeLine($conn, apiProjectCtx($apiKey), $pid, $lid));
    apiRespond(['id' => $lid, 'deleted' => true]);
}

/**
 * A by-account breakdown for the API (#282 slice 5): the account on each row as a reference.
 *
 * @param array $b  from projectAccountBreakdown() or one currency of projectAccountPortfolio()
 */
function apiSerializeBreakdown(array $b): array {
    // 6.4.0: a catalogue view's row names a catalogue account ({id, code, name, catalogue: true}) or {not_mapped: true}.
    $ref = fn(array $a) => !empty($a['not_mapped']) ? ['not_mapped' => true] : (!empty($a['catalogue']) ? ['id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'catalogue' => true] : apiAccountRef($a));
    $row = fn(array $r) => ['account' => $r['account'] === null ? null : $ref($r['account']), 'planned' => $r['planned'], 'actual' => $r['actual'], 'forecast' => $r['forecast'], 'minutes' => (int)$r['minutes']];
    $sections = [];
    foreach ($b['sections'] as $kind => $s) $sections[$kind] = ['rows' => array_map($row, $s['rows']), 'planned' => $s['planned'], 'actual' => $s['actual'], 'forecast' => $s['forecast'], 'minutes' => (int)$s['minutes']];
    return ['currency' => $b['currency'], 'sections' => $sections, 'unassigned' => $b['unassigned'] === null ? null : $row($b['unassigned']),
        'costs' => $b['costs'], 'income' => $b['income'], 'net' => $b['net']] + (isset($b['projects']) ? ['projects' => $b['projects']] : []);
}

/**
 * GET /projects/by-account - costs and income by account across the projects this key may
 * see (#282 slice 5), one breakdown per currency - never added across currencies. Accounts
 * are matched on code. Optional ?status= (comma-separated) and ?company_id=.
 */
function apiProjectsByAccount(PDO $conn, array $apiKey, array $params, array $body): void {
    require_once dirname(__DIR__, 3) . '/includes/projects/accounts.php';
    if (!projectAccountsReady($conn) || !projectTaskAccountsReady($conn) || !projectIncomeReady($conn)) apiError(409, 'not_ready', 'Run Database Verification to switch the chart of accounts on.');
    $where = ['1=1']; $args = [];
    if (!empty($_GET['status'])) {
        $statuses = array_values(array_filter(array_map('trim', explode(',', (string)$_GET['status']))));
        $where[] = 'p.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        $args = array_merge($args, $statuses);
    }
    if (isset($_GET['company_id']) && $_GET['company_id'] !== '') {
        $cid = (int)$_GET['company_id'];
        if (!apiKeyCanAccessTenant($conn, $apiKey, $cid)) apiError(403, 'forbidden', 'This key cannot access that company.');
        $where[] = ($cid === getDefaultTenantId($conn)) ? '(p.tenant_id = ? OR p.tenant_id IS NULL)' : 'p.tenant_id = ?';
        $args[] = $cid;
    }
    // The same scope as GET /projects: the key's companies, and members-only projects as its analyst.
    [$scopeSql, $scopeArgs] = apiKeyTenantFilter($conn, $apiKey, 'p');
    require_once dirname(__DIR__, 3) . '/includes/projects/visibility.php';
    [$vSql, $vArgs] = projectVisibleSql($conn, (int)($apiKey['analyst_id'] ?? 0), 'p');
    $st = $conn->prepare("SELECT p.* FROM projects p WHERE " . implode(' AND ', $where) . $scopeSql . $vSql);
    $st->execute(array_merge($args, $scopeArgs, $vArgs));
    $out = [];
    // 6.4.0: ?by=catalogue - grouped by the second catalogue (409 when it is not set up).
    $byCat = ($_GET['by'] ?? '') === 'catalogue';
    if ($byCat) {
        require_once dirname(__DIR__, 3) . '/includes/services/catalogue_accounts.php';
        if (CatalogueAccountsService::name($conn) === '') apiError(409, 'not_ready', 'The second catalogue is not set up: name it on System -> Chart of Accounts first.');
    }
    foreach (projectAccountPortfolio($conn, $st->fetchAll(PDO::FETCH_ASSOC), $byCat) as $b) $out[] = apiSerializeBreakdown($b);
    apiRespond($out);
}

/** An account in a project answer (#282): id, code, name, kind. */
function apiAccountRef(array $a): array {
    return ['id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'kind' => $a['kind']];
}

// @param array $l  one entry of projectBudgetDetail()'s 'lines' list, already worked out (actual source, contract, forecast)
function apiSerializeBudgetLine(array $l): array {
    return [
        'id'              => $l['id'],
        'title'           => $l['title'],
        'category'        => $l['category'],
        'planned'         => $l['planned'],
        'actual'          => $l['actual'],
        'actual_entered'  => $l['actual_typed'],
        'actual_source'   => $l['actual_source'],
        'currency_mismatch' => $l['currency_mismatch'],
        'contract'        => $l['contract'] ? ['id' => $l['contract']['id'], 'title' => $l['contract']['title'], 'number' => $l['contract']['number'],
                                               'value' => $l['contract']['value'], 'currency' => $l['contract']['currency']] : null,
        'cost_centre'     => $l['cost_centre'],
        'notes'           => $l['notes'],
        // 3.3.0
        'planned_date'    => $l['planned_date'],
        'spent_date'      => $l['spent_date'],
        'forecast'        => $l['forecast'],
        'forecast_entered'=> $l['forecast_typed'],
        // #282: the account(s) it counts in - [] = the project's account for other spending.
        'accounts'        => array_map(fn($a) => ['id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'kind' => $a['kind'], 'percent' => $a['percent']], $l['accounts'] ?? []),
        'account_split'   => $l['account_split'] ?? null,
        // A cost of one task of the project (null = the project as a whole).
        'task_id'         => $l['task']['id'] ?? null,
        'task'            => $l['task'] ?? null,
    ];
}

/** GET /projects/{id}/budget - totals, labour and lines, in the project's currency. Never one person's rate. */
function apiProjectBudget(PDO $conn, array $apiKey, array $params, array $body): void {
    $p = apiLoadProject($conn, $apiKey, (int)$params[0]);
    if (!projectBudgetReady($conn)) apiError(409, 'not_ready', 'Run Database Verification to switch budgets on.');
    $d = projectBudgetDetail($conn, $p, (int)$apiKey['analyst_id']);
    apiRespond([
        'currency'    => $d['currency'],
        'planned'     => $d['planned'],
        'actual'      => $d['actual'],
        'remaining'   => $d['remaining'],
        'forecast'    => $d['forecast'],       // 3.3.0: what it is now expected to cost
        'cost_basis'  => $d['cost_basis'],     // what the cost tolerance measures: actual | forecast
        'labour'      => [
            'mode'             => $d['labour_mode'],
            'minutes'          => $d['labour']['minutes'],
            'cost'             => $d['labour']['cost'],
            'unpriced_minutes' => $d['labour']['unpriced_minutes'],
            'to_come_hours'    => $d['labour_to_come']['hours'],
            'to_come_cost'     => $d['labour_to_come']['counted'] ? $d['labour_to_come']['cost'] : null,
        ],
        'lines'       => array_map('apiSerializeBudgetLine', $d['lines']),
        // #282: where time and lines without an account count; source = project | install.
        // #282 slice 5: costs and income by account; the costs add up to planned / actual / forecast.
        'by_account' => $d['by_account'] === null ? null : apiSerializeBreakdown($d['by_account']),
        // 6.4.0: the same breakdown grouped by the second catalogue (null when it is not set up), and its name.
        'by_catalogue'   => empty($d['by_catalogue']) ? null : apiSerializeBreakdown($d['by_catalogue']),
        'catalogue_name' => ($d['catalogue_name'] ?? '') !== '' ? $d['catalogue_name'] : null,
        // #282 slice 4: money the project brings in - never in planned / actual above.
        'income' => $d['income'] === null ? null : [
            'planned' => $d['income']['planned'], 'received' => $d['income']['received'],
            'lines' => array_map('apiSerializeIncomeLine', $d['income']['lines']),
        ],
        // #282 slice 3: where the logged time counts; account null = not assigned to one.
        'labour_by_account' => $d['labour_by_account'] === null ? null : array_map(fn($r) => [
            'account' => $r['account'] === null ? null : apiAccountRef($r['account']), 'minutes' => $r['minutes'], 'cost' => $r['cost'], 'is_default' => $r['default'],
        ], $d['labour_by_account']),
        'default_accounts' => $d['default_accounts'] === null ? null : array_map(fn($a) => $a === null ? null : ['id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'kind' => $a['kind'], 'source' => $a['source']], $d['default_accounts']),
    ]);
}

/**
 * GET /projects/{id}/tasks/{task_id}/accounts - where a task's time counts (#282 slice 3):
 * its own split now (null = none of its own), its parent's for a subtask, and its history.
 */
function apiProjectTaskAccounts(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $tid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    require_once dirname(__DIR__, 3) . '/includes/projects/accounts.php';
    [$taskProject, $task] = apiProjectTry(fn() => ProjectToolsService::taskProject($conn, $tid));
    if ($taskProject !== $pid) apiError(404, 'not_found', 'That task is not part of this project.');
    $parentId = (int)($task['parent_task_id'] ?? 0);
    $v = projectTaskAccountVersions($conn, array_filter([$tid, $parentId]));
    $shares = fn(array $s) => array_map(fn($a) => apiAccountRef($a) + ['percent' => $a['percent']], $s);
    $latest = fn(array $vs) => $vs && end($vs)['shares'] ? $shares(end($vs)['shares']) : null;
    apiRespond([
        'task_id'  => $tid,
        'accounts' => $latest($v[$tid] ?? []),
        'parent_accounts' => $parentId ? $latest($v[$parentId] ?? []) : null,
        'history'  => array_map(fn($x) => ['from' => $x['from'], 'accounts' => $shares($x['shares'])], $v[$tid] ?? []),
    ]);
}

/** PATCH /projects/{id}/tasks/{task_id}/accounts - set where a task's time counts: {accounts: [] | [{account_id}] | [{account_id, percent}, ...]}. */
function apiProjectTaskAccountsSet(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $tid] = [(int)$params[0], (int)$params[1]];
    apiLoadProject($conn, $apiKey, $pid);
    if (!array_key_exists('accounts', $body)) apiError(422, 'missing_field', "Send 'accounts': [] for none of its own, [{account_id}] for one, or [{account_id, percent}, ...] adding up to 100.");
    apiProjectTry(fn() => ProjectToolsService::setTaskAccounts($conn, apiProjectCtx($apiKey), $pid, $tid, $body['accounts']));
    apiProjectTaskAccounts($conn, $apiKey, $params, []);
}

/** PATCH /projects/{id}/budget - the project's default accounts (#282): labour_account_id, other_account_id (null = the install's default). */
function apiProjectBudgetUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    $p = apiLoadProject($conn, $apiKey, $pid);
    $in = array_intersect_key($body, array_flip(['labour_account_id', 'other_account_id']));
    if (!$in) apiError(422, 'missing_field', 'Send labour_account_id and/or other_account_id.');
    apiProjectTry(fn() => ProjectToolsService::setDefaultAccounts($conn, apiProjectCtx($apiKey), $pid, $in));
    apiProjectBudget($conn, $apiKey, $params, []);
}

/**
 * One budget line of a project as the analyst sees it in the budget detail, or answers
 * 404 and stops.
 *
 * @param array $p  the decorated project row as apiLoadProject() returns it
 * @param int $lineId  the budget line id, which must belong to that project
 */
function apiProjectBudgetLine(PDO $conn, array $p, int $lineId, int $analystId): array {
    foreach (projectBudgetDetail($conn, $p, $analystId)['lines'] as $l) if ($l['id'] === $lineId) return $l;
    apiError(404, 'not_found', 'Budget line not found.');
    return [];
}

/** POST /projects/{id}/budget-lines - adds a budget line through ProjectToolsService and returns it. */
function apiProjectBudgetLinesCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    $p = apiLoadProject($conn, $apiKey, $pid);
    $in = array_intersect_key($body, array_flip(['title', 'category', 'planned', 'actual', 'contract_id', 'cost_centre_id', 'notes', 'planned_date', 'spent_date', 'forecast', 'accounts', 'account_split', 'task_id']));
    $id = apiProjectTry(fn() => ProjectToolsService::saveBudgetLine($conn, apiProjectCtx($apiKey), $pid, $in));
    apiRespond(apiSerializeBudgetLine(apiProjectBudgetLine($conn, $p, (int)$id, (int)$apiKey['analyst_id'])), 201);
}

/**
 * PATCH /projects/{id}/budget-lines/{lineId} - updates a budget line through
 * ProjectToolsService and returns it. Fields the body leaves out keep their stored
 * values.
 */
function apiProjectBudgetLinesUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $lid] = [(int)$params[0], (int)$params[1]];
    $p = apiLoadProject($conn, $apiKey, $pid);
    $cur = apiProjectBudgetLine($conn, $p, $lid, (int)$apiKey['analyst_id']);
    $in = array_intersect_key($body, array_flip(['title', 'category', 'planned', 'actual', 'contract_id', 'cost_centre_id', 'notes', 'planned_date', 'spent_date', 'forecast', 'accounts', 'account_split', 'task_id']));
    if (!$in) apiError(422, 'missing_field', 'No fields to update.');
    // PATCH: what the body leaves out keeps its stored value.
    $merged = $in + [
        'title' => $cur['title'], 'category' => $cur['category'], 'planned' => $cur['planned'], 'actual' => $cur['actual_typed'],
        'contract_id' => $cur['contract']['id'] ?? null, 'cost_centre_id' => $cur['cost_centre']['id'] ?? null, 'notes' => $cur['notes'],
        // accounts and task_id are deliberately NOT filled in: left out, saveBudgetLine() keeps them.
        'planned_date' => $cur['planned_date'], 'spent_date' => $cur['spent_date'], 'forecast' => $cur['forecast_typed'],
    ];
    apiProjectTry(fn() => ProjectToolsService::saveBudgetLine($conn, apiProjectCtx($apiKey), $pid, $merged + ['id' => $lid]));
    apiRespond(apiSerializeBudgetLine(apiProjectBudgetLine($conn, $p, $lid, (int)$apiKey['analyst_id'])));
}

/** DELETE /projects/{id}/budget-lines/{lineId} - deletes a budget line through ProjectToolsService. */
function apiProjectBudgetLinesDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    [$pid, $lid] = [(int)$params[0], (int)$params[1]];
    $p = apiLoadProject($conn, $apiKey, $pid);
    apiProjectBudgetLine($conn, $p, $lid, (int)$apiKey['analyst_id']);
    apiProjectTry(fn() => ProjectToolsService::deleteBudgetLine($conn, apiProjectCtx($apiKey), $pid, $lid));
    apiRespond(['id' => $params[1], 'deleted' => true]);
}

// ---------------------------------------------------------------------------
// Tasks, connections, history (read-only)
// ---------------------------------------------------------------------------
/** GET /projects/{id}/tasks - its top-level tasks. Change them through /tasks. */
function apiProjectTasks(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    $t = $conn->prepare("SELECT t.id, t.title, t.project_stage_id, ts.name AS status_name, COALESCE(ts.is_closed, 0) AS is_closed,
                                t.due_date, t.assigned_analyst_id, an.full_name AS assignee_name
                           FROM tasks t
                      LEFT JOIN task_statuses ts ON ts.id = t.status_id
                      LEFT JOIN analysts an ON an.id = t.assigned_analyst_id
                          WHERE t.project_id = ? AND t.parent_task_id IS NULL
                       ORDER BY t.board_position, t.id");
    $t->execute([$pid]);
    apiRespond(array_map(fn($r) => [
        'id'       => (int)$r['id'],
        'title'    => $r['title'],
        'stage_id' => $r['project_stage_id'] === null ? null : (int)$r['project_stage_id'],
        'status'   => $r['status_name'],
        'is_done'  => (bool)(int)$r['is_closed'],
        'due_date' => $r['due_date'],
        'assignee' => $r['assigned_analyst_id'] === null ? null : ['id' => (int)$r['assigned_analyst_id'], 'name' => $r['assignee_name']],
    ], $t->fetchAll(PDO::FETCH_ASSOC)));
}

/** GET /projects/{id}/links - what it is connected to, only the kinds the key's analyst may open. */
function apiProjectLinks(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    require_once dirname(__DIR__, 3) . '/includes/projects/links.php';
    $links = apiProjectTry(fn() => projectLinks($conn, apiProjectCtx($apiKey), $pid));
    $out = [];
    foreach ($links as $kind => $rows) {
        $out[$kind] = array_map(fn($r) => ['id' => (int)$r['id'], 'label' => $r['label'], 'detail' => $r['sub'] ?? null, 'status' => $r['status'] ?? null], $rows);
    }
    apiRespond((object)$out);
}

/** GET /projects/{id}/history - newest first, paged. */
function apiProjectHistory(PDO $conn, array $apiKey, array $params, array $body): void {
    $pid = (int)$params[0];
    apiLoadProject($conn, $apiKey, $pid);
    [$page, $perPage, $offset] = apiPagination();
    $count = $conn->prepare("SELECT COUNT(*) FROM project_audit WHERE project_id = ?");
    $count->execute([$pid]);
    $total = (int)$count->fetchColumn();
    $st = $conn->prepare("SELECT h.id, h.field_name, h.old_value, h.new_value, h.source, h.created_datetime, h.analyst_id, a.full_name
                            FROM project_audit h LEFT JOIN analysts a ON a.id = h.analyst_id
                           WHERE h.project_id = ? ORDER BY h.id DESC LIMIT $perPage OFFSET $offset");
    $st->execute([$pid]);
    apiRespond(array_map(fn($r) => [
        'id' => (int)$r['id'], 'field' => $r['field_name'], 'old_value' => $r['old_value'], 'new_value' => $r['new_value'],
        'source' => $r['source'], 'analyst' => $r['analyst_id'] === null ? null : ['id' => (int)$r['analyst_id'], 'name' => $r['full_name']],
        'created_at' => apiIsoDate($r['created_datetime']),
    ], $st->fetchAll(PDO::FETCH_ASSOC)), 200, ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int)ceil($total / max(1, $perPage))]);
}
