<?php
/**
 * ProblemsService — the shared write rules for Problem Management: create/update
 * a problem (with the per-field audit trail + PRB-##### numbering), delete, the
 * append-only notes journal, and incident/change linking with the same-company
 * rule.
 *
 * Shared by the UI endpoints (api/problem-management/*.php) and the REST API
 * (api/v1/resources/problems.php).
 *
 * TENANCY — this is the first tenant-scoped module on the service layer. Every
 * by-id read/write is gated by the actor's company scope via ctx->companyScope
 * (null = all companies, else the accessible tenant ids). The generic
 * canAccessTenantRow() mirrors apiKeyCanAccessTenantRow() / analystCanAccessX()
 * exactly (NULL tenant_id normalises to the Default company), so a problem or
 * ticket outside the caller's scope is a 404 for BOTH transports. The "acting
 * company" for a *create* is resolved by the adapter (the API's explicit
 * company_id / key default, the UI's active tenant) and passed in as $tenantId —
 * it is auth-adjacent, like actorId.
 *
 * Canonical behaviour = the API resource's, so the API stays byte-identical
 * while the UI's looser writes converge: unknown status/priority/analyst → 422,
 * empty text → null, a duplicate link → 409, and an unlink / edit of something
 * gone → 404 (the UI silently succeeded).
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
require_once __DIR__ . '/../search/records.php';   // Global Search: keep each problem's corpus row current

class ProblemsService
{
    // ======================================================================
    //  Problems
    // ======================================================================

    /**
     * Create a problem in the given (adapter-resolved) tenant. Returns the id.
     * The adapter has already resolved + scope-checked $tenantId.
     *
     * @param array $in  the fields: title (required), description, status_id or status (name), priority_id or priority,
     *     assigned_analyst_id, root_cause, workaround, is_known_error
     */
    public static function createProblem(PDO $conn, ActorContext $ctx, int $tenantId, array $in): int
    {
        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') {
            throw new ServiceError('validation', 'missing_field', "'title' is required.");
        }
        $actorId = $ctx->actorId;

        $statusRes = self::resolveStatus($conn, $in);
        if ($statusRes === null) {
            $row = $conn->query(
                "SELECT id, name, is_closed FROM problem_statuses WHERE is_default = 1 ORDER BY display_order LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            $statusRes = $row ? [(int)$row['id'], $row['name'], (int)$row['is_closed']] : [null, null, 0];
        }
        $priorityRes = self::resolvePriority($conn, $in) ?? [null, null];

        $analystId = null;
        if (isset($in['assigned_analyst_id']) && $in['assigned_analyst_id'] !== '') {
            $analystId = (int)$in['assigned_analyst_id'];
            self::resolveAnalyst($conn, $analystId);
        }

        $description  = trim((string)($in['description'] ?? '')) ?: null;
        $rootCause    = trim((string)($in['root_cause'] ?? '')) ?: null;
        $workaround   = trim((string)($in['workaround'] ?? '')) ?: null;
        $isKnownError = !empty($in['is_known_error']) ? 1 : 0;

        $conn->prepare(
            "INSERT INTO problems (
                tenant_id, title, description, status_id, priority_id, assigned_analyst_id,
                root_cause, workaround, is_known_error, created_by_id,
                created_datetime, updated_datetime
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        )->execute([
            $tenantId, $title, $description, $statusRes[0], $priorityRes[0], $analystId,
            $rootCause, $workaround, $isKnownError, $actorId,
        ]);
        $problemId = (int)$conn->lastInsertId();

        $conn->prepare("UPDATE problems SET problem_number = ? WHERE id = ?")
             ->execute(['PRB-' . str_pad((string)$problemId, 5, '0', STR_PAD_LEFT), $problemId]);

        self::auditWrite($conn, $problemId, $actorId, 'created', null, null, null);
        searchIndexRecordSafe($conn, SEARCH_SOURCE_PROBLEM, $problemId);   // Global Search; never fails the save

        try {
            WorkflowEngine::dispatch('problem.created', [
                'problem' => [
                    'id'                  => $problemId,
                    'problem_number'      => 'PRB-' . str_pad((string)$problemId, 5, '0', STR_PAD_LEFT),
                    'title'               => $title,
                    'status_id'           => $statusRes[0],
                    'priority_id'         => $priorityRes[0],
                    'assigned_analyst_id' => $analystId,
                    'is_known_error'      => $isKnownError,
                    'company_id'          => $tenantId,
                ],
            ]);
        } catch (Exception $wfEx) {
            error_log('Workflow dispatch error in problem service (created): ' . $wfEx->getMessage());
        }

        return $problemId;
    }

    /**
     * Apply a partial set of updates to a problem. Returns void; adapter reloads.
     *
     * @param int $problemId  the problem to change
     * @param array $in  only the fields to change - same keys as createProblem(); a key present with '' or null clears it
     */
    public static function updateProblem(PDO $conn, ActorContext $ctx, int $problemId, array $in): void
    {
        $current = self::loadProblem($conn, $ctx, $problemId);   // 404 if gone / out of scope
        if (!$in) {
            throw new ServiceError('validation', 'missing_field', 'No fields to update.');
        }
        $actorId = $ctx->actorId;

        $updates = [];
        $args    = [];
        $audits  = [];   // [field_key, old, new]

        if (array_key_exists('title', $in)) {
            $title = trim((string)$in['title']);
            if ($title === '') {
                throw new ServiceError('validation', 'invalid_field', "'title' cannot be empty.");
            }
            if ($title !== $current['title']) {
                $updates[] = 'title = ?';
                $args[]    = $title;
                $audits[]  = ['title', $current['title'], $title];
            }
        }
        if (array_key_exists('description', $in)) {
            $description = trim((string)$in['description']) ?: null;
            if ($description !== $current['description']) {
                $updates[] = 'description = ?';
                $args[]    = $description;
                $audits[]  = ['description', $current['description'], $description];
            }
        }

        // Status — closed_datetime transitions mirror save.php.
        $oldIsClosed = (int)($current['status_is_closed'] ?? 0);
        $statusChangedTo = null;
        $statusRes = self::resolveStatus($conn, $in);
        if ($statusRes !== null && $statusRes[0] !== (int)$current['status_id']) {
            [$newStatusId, $newStatusName, $newIsClosed] = $statusRes;
            $updates[] = 'status_id = ?';
            $args[]    = $newStatusId;
            if ($newIsClosed && !$oldIsClosed) $updates[] = 'closed_datetime = UTC_TIMESTAMP()';
            if (!$newIsClosed && $oldIsClosed) $updates[] = 'closed_datetime = NULL';
            $audits[] = ['status', $current['status_name'], $newStatusName];
            $statusChangedTo = $newStatusId;
        }

        $priorityRes = self::resolvePriority($conn, $in);
        if ($priorityRes !== null) {
            [$newPriorityId, $newPriorityName] = $priorityRes;
            if ($newPriorityId !== ($current['priority_id'] !== null ? (int)$current['priority_id'] : null)) {
                $updates[] = 'priority_id = ?';
                $args[]    = $newPriorityId;
                $audits[]  = ['priority', $current['priority_name'], $newPriorityName];
            }
        }

        if (array_key_exists('assigned_analyst_id', $in)) {
            $newAnalystId = ($in['assigned_analyst_id'] === '' || $in['assigned_analyst_id'] === null)
                ? null : (int)$in['assigned_analyst_id'];
            $newAnalystName = $newAnalystId !== null ? self::resolveAnalyst($conn, $newAnalystId) : null;
            $oldAnalystId = $current['assigned_analyst_id'] !== null ? (int)$current['assigned_analyst_id'] : null;
            if ($newAnalystId !== $oldAnalystId) {
                $updates[] = 'assigned_analyst_id = ?';
                $args[]    = $newAnalystId;
                $audits[]  = ['assigned_to', $current['analyst_name'], $newAnalystName];
            }
        }

        foreach (['root_cause', 'workaround'] as $field) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            $newVal = trim((string)$in[$field]) ?: null;
            if ($newVal !== $current[$field]) {
                $updates[] = "$field = ?";
                $args[]    = $newVal;
                $audits[]  = [$field, $current[$field], $newVal];
            }
        }

        if (array_key_exists('is_known_error', $in)) {
            $newKE = !empty($in['is_known_error']) ? 1 : 0;
            if ($newKE !== (int)$current['is_known_error']) {
                $updates[] = 'is_known_error = ?';
                $args[]    = $newKE;
                $audits[]  = ['known_error', ((int)$current['is_known_error']) ? 'Yes' : 'No', $newKE ? 'Yes' : 'No'];
            }
        }

        if (!$updates) {
            return; // idempotent
        }

        $updates[] = 'updated_datetime = UTC_TIMESTAMP()';
        $args[]    = $problemId;
        $conn->prepare('UPDATE problems SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($args);
        searchIndexRecordSafe($conn, SEARCH_SOURCE_PROBLEM, $problemId);

        foreach ($audits as [$field, $old, $new]) {
            self::auditWrite($conn, $problemId, $actorId, 'modified', $field, $old, $new);
        }

        // GH #513: resolved (open -> closed) - tell the people working its open
        // linked tickets, and say so on each ticket. Never blocks the save.
        if ($statusChangedTo !== null && $newIsClosed && !$oldIsClosed) {
            try {
                self::tellLinkedTickets($conn, $ctx, $problemId, $current);
            } catch (Throwable $e) {
                error_log('Problem ' . $problemId . ' resolved: telling linked tickets failed: ' . $e->getMessage());
            }
        }

        if ($statusChangedTo !== null) {
            try {
                WorkflowEngine::dispatch('problem.status_changed', [
                    'problem' => [
                        'id'                  => $problemId,
                        'problem_number'      => $current['problem_number'],
                        'title'               => array_key_exists('title', $in) ? trim((string)$in['title']) : $current['title'],
                        'status_id'           => $statusChangedTo,
                        'priority_id'         => $current['priority_id'] !== null ? (int)$current['priority_id'] : null,
                        'assigned_analyst_id' => $current['assigned_analyst_id'] !== null ? (int)$current['assigned_analyst_id'] : null,
                        'company_id'          => $current['tenant_id'] !== null ? (int)$current['tenant_id'] : null,
                    ],
                ]);
            } catch (Exception $wfEx) {
                error_log('Workflow dispatch error in problem service (status_changed): ' . $wfEx->getMessage());
            }
        }
    }

    // ======================================================================
    //  A resolved problem and its linked tickets (GH #513)
    // ======================================================================

    /**
     * The open tickets linked to a problem - not in the trash, in a status that
     * is not closed. $analystId limits it to the tickets that analyst may see
     * (their departments, as the problem page lists them); null = every one, for
     * telling their assignees, which is the system's doing, not a person's.
     *
     * @return array<int,array{id:int,ticket_number:?string,subject:?string,status:?string,assigned_analyst_id:?int,assignee:?string}>
     */
    public static function openLinkedTickets(PDO $conn, int $problemId, ?int $analystId = null): array
    {
        $scopeSql = ''; $scopeArgs = [];
        if ($analystId !== null) {
            require_once __DIR__ . '/../ticket_department_scope.php';
            [$scopeSql, $scopeArgs] = ticketDepartmentScopeSql($conn, $analystId, 't');
        }
        $st = $conn->prepare(
            "SELECT t.id, t.ticket_number, t.subject, ts.name AS status,
                    t.assigned_analyst_id, a.full_name AS assignee
               FROM problem_tickets pt
               JOIN tickets t ON t.id = pt.ticket_id
               JOIN ticket_statuses ts ON ts.id = t.status_id
               LEFT JOIN analysts a ON a.id = t.assigned_analyst_id
              WHERE pt.problem_id = ? AND t.deleted_datetime IS NULL AND ts.is_closed = 0" . $scopeSql . "
              ORDER BY t.created_datetime"
        );
        $st->execute(array_merge([$problemId], $scopeArgs));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['assigned_analyst_id'] = $r['assigned_analyst_id'] !== null ? (int)$r['assigned_analyst_id'] : null;
        }
        return $rows;
    }

    /**
     * The problem has just been resolved: a line in each open linked ticket's
     * history, and ONE bell notification per assignee (problem.resolved, which
     * they can switch off in Preferences) - not one per ticket. Called by
     * updateProblem() on the open -> closed move only, so reopening and closing
     * again tells them again.
     *
     * @param array $problem  the problem row as loadProblem() read it
     * @return array{tickets:int,told:int}
     */
    private static function tellLinkedTickets(PDO $conn, ActorContext $ctx, int $problemId, array $problem): array
    {
        require_once __DIR__ . '/tickets.php';
        require_once __DIR__ . '/notifications.php';
        $tickets = self::openLinkedTickets($conn, $problemId);
        $ref = (string)($problem['problem_number'] ?: ('#' . $problemId));
        $byAssignee = [];
        foreach ($tickets as $t) {
            TicketsService::auditWriteBy($conn, $t['id'], $ctx, 'Problem', null, $ref . ' resolved');
            if ($t['assigned_analyst_id'] !== null) $byAssignee[$t['assigned_analyst_id']][] = $t;
        }
        $told = 0;
        $languages = NotificationsService::languages($conn, array_keys($byAssignee));
        foreach ($byAssignee as $analystId => $theirs) {
            $refs = implode(', ', array_map(fn($t) => $t['ticket_number'] ?: ('#' . $t['id']), $theirs));
            $id = NotificationsService::notify($conn, [
                'analyst_id'  => $analystId,
                'event_type'  => 'problem.resolved',
                'entity_type' => 'problem',
                'entity_id'   => $problemId,
                'entity_ref'  => $ref,
                'title'       => (string)$problem['title'],
                'body' => I18n::tFor($languages[$analystId] ?? 'en',
                    count($theirs) === 1 ? 'common.bell.resolved_one' : 'common.bell.resolved',
                    ['count' => count($theirs), 'refs' => $refs]),
                'actor_id'    => $ctx->actorId,
                'actor_name'  => $ctx->actorName,
                'reason'      => 'assignee',
            ]);
            if ($id !== null) $told++;
        }
        return ['tickets' => count($tickets), 'told' => $told];
    }

    /**
     * Close some of a resolved problem's open linked tickets in one go - the
     * Close dialog on the problem page. Each ticket goes through
     * TicketsService::updateTicket(), so its own closing rules apply (fields that
     * must be filled in, access): a ticket that cannot close is reported with the
     * reason and the rest still close. An internal note naming the problem (and
     * its root cause) is added first.
     *
     * @param int[]  $ticketIds   tickets to close; only those still open and linked are touched
     * @param int    $statusId    a ticket status that is closed
     * @param string $note        the internal note; '' adds none
     * @param bool   $emailRequesters  send the usual closing email and survey (off by default on the page)
     * @return array{closed:int[],failed:array<int,array{id:int,ticket_number:?string,error:string}>}
     */
    public static function closeLinkedTickets(PDO $conn, ActorContext $ctx, int $problemId, array $ticketIds,
                                              int $statusId, string $note, bool $emailRequesters): array
    {
        require_once __DIR__ . '/tickets.php';
        $problem = self::loadProblem($conn, $ctx, $problemId);   // 404 if gone / out of scope
        if (empty($problem['status_is_closed'])) {
            throw new ServiceError('conflict', 'conflict', 'Resolve the problem before closing its tickets.');
        }
        $st = $conn->prepare("SELECT is_closed FROM ticket_statuses WHERE id = ?");
        $st->execute([$statusId]);
        if ((int)$st->fetchColumn() !== 1) {
            throw new ServiceError('validation', 'invalid_field', 'Choose a ticket status that closes the ticket.');
        }
        // Only tickets still open, still linked to THIS problem: ids from the browser are a wish list.
        $open = [];
        foreach (self::openLinkedTickets($conn, $problemId) as $t) $open[$t['id']] = $t;
        $closed = []; $failed = [];
        foreach (array_unique(array_map('intval', $ticketIds)) as $id) {
            if (!isset($open[$id])) continue;
            try {
                // Closing rules first, so a ticket that cannot close gets no stray note.
                TicketsService::updateTicket($conn, $ctx, $id, ['status_id' => $statusId, 'send_close_email' => $emailRequesters], true);
                if (trim($note) !== '') {
                    TicketsService::createNote($conn, $ctx, $id, ['text' => $note, 'is_internal' => true]);
                }
                $closed[] = $id;
            } catch (ServiceError $e) {
                $failed[] = ['id' => $id, 'ticket_number' => $open[$id]['ticket_number'], 'error' => $e->getMessage()];
            }
        }
        if ($closed) {
            self::auditWrite($conn, $problemId, $ctx->actorId, 'modified', 'Linked tickets closed', null, (string)count($closed));
        }
        return ['closed' => $closed, 'failed' => $failed];
    }

    /**
     * Delete a problem permanently (tidies change_relations, cascades children).
     *
     * @param int $problemId  the problem to delete
     */
    public static function deleteProblem(PDO $conn, ActorContext $ctx, int $problemId): void
    {
        $row = self::loadProblem($conn, $ctx, $problemId);   // 404 if gone / out of scope
        try {
            $conn->prepare("DELETE FROM change_relations WHERE related_type = 'problem' AND related_id = ?")
                 ->execute([$problemId]);
        } catch (Exception) { /* change module absent */ }
        $conn->prepare("DELETE FROM problems WHERE id = ?")->execute([$problemId]);
        searchUnindexRecordSafe($conn, SEARCH_SOURCE_PROBLEM, $problemId);
        WorkflowEngine::dispatch('problem.deleted', ['problem' => ['id' => $problemId, 'problem_number' => $row['problem_number'] ?? null, 'title' => $row['title'] ?? null]]);
    }

    // ======================================================================
    //  Notes
    // ======================================================================

    /**
     * Append a journal note. Returns the note id (read AFTER touch, mirroring the API).
     *
     * @param int $problemId  the problem the note goes on
     * @param array $in  note - the note text (required)
     */
    public static function addNote(PDO $conn, ActorContext $ctx, int $problemId, array $in): int
    {
        self::loadProblem($conn, $ctx, $problemId);   // 404 if gone / out of scope
        $note = trim((string)($in['note'] ?? ''));
        if ($note === '') {
            throw new ServiceError('validation', 'missing_field', "'note' is required.");
        }
        $conn->prepare("INSERT INTO problem_notes (problem_id, analyst_id, note, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$problemId, $ctx->actorId, $note]);
        self::touch($conn, $problemId);
        return (int)$conn->lastInsertId();
    }

    // ======================================================================
    //  Incident (ticket) linking
    // ======================================================================

    /**
     * Link an incident. Returns [problem_id, ticket_id, ticket_number, linked].
     *
     * @param int $problemId  the problem to link to
     * @param array $in  ticket_id - the incident (ticket) to link; must be in the actor's scope and the same company
     */
    public static function linkTicket(PDO $conn, ActorContext $ctx, int $problemId, array $in): array
    {
        $problem = self::loadProblem($conn, $ctx, $problemId);   // 404
        $actorId = $ctx->actorId;

        $ticketId = isset($in['ticket_id']) ? (int)$in['ticket_id'] : 0;
        if ($ticketId <= 0) {
            throw new ServiceError('validation', 'missing_field', "'ticket_id' is required.");
        }
        // The actor must be able to see the ticket too (its company scope).
        if (!self::canAccessTenantRow($conn, $ctx, 'tickets', $ticketId)) {
            throw new ServiceError('not_found', 'not_found', 'Ticket not found.');
        }
        $tStmt = $conn->prepare("SELECT ticket_number, tenant_id FROM tickets WHERE id = ? AND deleted_datetime IS NULL");
        $tStmt->execute([$ticketId]);
        $ticket = $tStmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) {
            throw new ServiceError('not_found', 'not_found', 'Ticket not found.');
        }

        // Same-company rule: NULL normalises to Default.
        if (isMultiTenant($conn)) {
            $default = getDefaultTenantId($conn);
            $pTid = $problem['tenant_id'] === null ? $default : (int)$problem['tenant_id'];
            $tTid = $ticket['tenant_id'] === null ? $default : (int)$ticket['tenant_id'];
            if ($pTid !== $tTid) {
                throw new ServiceError('validation', 'invalid_field', 'That incident belongs to a different company than this problem.');
            }
        }

        $dup = $conn->prepare("SELECT id FROM problem_tickets WHERE problem_id = ? AND ticket_id = ?");
        $dup->execute([$problemId, $ticketId]);
        if ($dup->fetchColumn()) {
            throw new ServiceError('conflict', 'conflict', 'This incident is already linked to this problem.');
        }

        $conn->prepare("INSERT INTO problem_tickets (problem_id, ticket_id, created_by_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$problemId, $ticketId, $actorId]);
        self::auditWrite($conn, $problemId, $actorId, 'modified', 'linked_incident', null, $ticket['ticket_number']);
        self::touch($conn, $problemId);

        return ['problem_id' => $problemId, 'ticket_id' => $ticketId, 'ticket_number' => $ticket['ticket_number'], 'linked' => true];
    }

    /**
     * Unlink an incident. 404 if not linked.
     *
     * @param int $problemId  the problem to unlink from
     */
    public static function unlinkTicket(PDO $conn, ActorContext $ctx, int $problemId, int $ticketId): void
    {
        self::loadProblem($conn, $ctx, $problemId);   // 404
        $stmt = $conn->prepare("DELETE FROM problem_tickets WHERE problem_id = ? AND ticket_id = ?");
        $stmt->execute([$problemId, $ticketId]);
        if ($stmt->rowCount() === 0) {
            throw new ServiceError('not_found', 'not_found', 'Link not found.');
        }
        // No audit row on unlink — parity with the UI.
        self::touch($conn, $problemId);
    }

    // ======================================================================
    //  Change linking (shared change_relations table, related_type='problem')
    // ======================================================================

    /**
     * Link the change that fixes a problem. Returns [problem_id, change_id, title, linked].
     *
     * @param int $problemId  the problem to link to
     * @param array $in  change_id - the change that fixes the problem
     */
    public static function linkChange(PDO $conn, ActorContext $ctx, int $problemId, array $in): array
    {
        self::loadProblem($conn, $ctx, $problemId);   // 404
        $actorId = $ctx->actorId;

        $changeId = isset($in['change_id']) ? (int)$in['change_id'] : 0;
        if ($changeId <= 0) {
            throw new ServiceError('validation', 'missing_field', "'change_id' is required.");
        }
        try {
            $cStmt = $conn->prepare("SELECT id, title FROM changes WHERE id = ?");
            $cStmt->execute([$changeId]);
            $change = $cStmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception) {
            throw new ServiceError('validation', 'invalid_field', 'Change Management is not available on this install.');
        }
        if (!$change) {
            throw new ServiceError('validation', 'invalid_field', "Unknown change id: {$changeId}");
        }

        $dup = $conn->prepare("SELECT id FROM change_relations WHERE change_id = ? AND related_type = 'problem' AND related_id = ?");
        $dup->execute([$changeId, $problemId]);
        if ($dup->fetchColumn()) {
            throw new ServiceError('conflict', 'conflict', 'This change is already linked to this problem.');
        }

        $conn->prepare(
            "INSERT INTO change_relations (change_id, related_type, related_id, relation_type, created_by_id, created_datetime)
             VALUES (?, 'problem', ?, 'fixes', ?, UTC_TIMESTAMP())"
        )->execute([$changeId, $problemId, $actorId]);
        self::auditWrite($conn, $problemId, $actorId, 'modified', 'linked_change', null, 'Change #' . $changeId);
        self::touch($conn, $problemId);

        return ['problem_id' => $problemId, 'change_id' => $changeId, 'title' => $change['title'], 'linked' => true];
    }

    /**
     * Unlink a change. 404 if not linked.
     *
     * @param int $problemId  the problem to unlink from
     * @param int $changeId  the change to unlink
     */
    public static function unlinkChange(PDO $conn, ActorContext $ctx, int $problemId, int $changeId): void
    {
        self::loadProblem($conn, $ctx, $problemId);   // 404
        try {
            $stmt = $conn->prepare("DELETE FROM change_relations WHERE change_id = ? AND related_type = 'problem' AND related_id = ?");
            $stmt->execute([$changeId, $problemId]);
        } catch (Exception) {
            throw new ServiceError('validation', 'invalid_field', 'Change Management is not available on this install.');
        }
        if ($stmt->rowCount() === 0) {
            throw new ServiceError('not_found', 'not_found', 'Link not found.');
        }
        // No audit row on unlink — parity with the UI.
        self::touch($conn, $problemId);
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /**
     * Load the joined problem row, enforcing the actor's company scope; 404 if
     * the problem is unknown OR outside scope (indistinguishable, by design).
     *
     * @param int $problemId  the problem to load
     */
    private static function loadProblem(PDO $conn, ActorContext $ctx, int $problemId): array
    {
        $stmt = $conn->prepare(
            "SELECT p.*,
                    ps.name AS status_name, ps.is_closed AS status_is_closed,
                    pp.name AS priority_name,
                    a.full_name AS analyst_name
             FROM problems p
             LEFT JOIN problem_statuses   ps ON ps.id = p.status_id
             LEFT JOIN problem_priorities pp ON pp.id = p.priority_id
             LEFT JOIN analysts           a  ON a.id  = p.assigned_analyst_id
             WHERE p.id = ?"
        );
        $stmt->execute([$problemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('not_found', 'not_found', 'Problem not found.');
        }
        if ($ctx->companyScope !== null && isMultiTenant($conn)) {
            $tid = $row['tenant_id'] === null ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
            if (!in_array($tid, $ctx->companyScope, true)) {
                throw new ServiceError('not_found', 'not_found', 'Problem not found.');
            }
        }
        return $row;
    }

    /**
     * May the actor access this row of a tenant-scoped table (by its company)?
     * Generic mirror of apiKeyCanAccessTenantRow / analystCanAccessTicket. $table
     * is a developer literal, never user input.
     *
     * @param string $table  the tenant-scoped table to look in - a developer literal, never user input
     * @param int $rowId  the id of the row in that table; 0 or less is always false
     */
    private static function canAccessTenantRow(PDO $conn, ActorContext $ctx, string $table, int $rowId): bool
    {
        if ($rowId <= 0) {
            return false;
        }
        $stmt = $conn->prepare("SELECT tenant_id FROM {$table} WHERE id = ?");
        $stmt->execute([$rowId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        if ($ctx->companyScope === null || !isMultiTenant($conn)) {
            return true;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
        return in_array($tid, $ctx->companyScope, true);
    }

    /**
     * Records one action or field change in the problem's audit trail.
     *
     * @param int $problemId  the problem the audit row belongs to
     * @param string $actionType  'created' or 'modified'
     * @param ?string $field  the field key that changed, e.g. 'status', 'linked_incident'; null for 'created'
     * @param ?string $old  the value before (cut to 1000 characters); null when none
     * @param ?string $new  the value after (cut to 1000 characters); null when none
     */
    private static function auditWrite(PDO $conn, int $problemId, int $analystId, string $actionType, ?string $field, ?string $old, ?string $new): void
    {
        $conn->prepare(
            "INSERT INTO problem_audit (problem_id, analyst_id, action_type, field_name, old_value, new_value, created_datetime)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
        )->execute([
            $problemId, $analystId, $actionType, $field,
            $old !== null ? mb_substr($old, 0, 1000) : null,
            $new !== null ? mb_substr($new, 0, 1000) : null,
        ]);
    }

    /**
     * Sets the problem's updated time to now.
     *
     * @param int $problemId  the problem to touch
     */
    private static function touch(PDO $conn, int $problemId): void
    {
        $conn->prepare("UPDATE problems SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$problemId]);
    }

    /**
     * Resolve a problem status by name or id. Returns [id, name, is_closed] or null.
     *
     * @param array $in  the request: status_id wins over status (a name); neither given returns null
     */
    private static function resolveStatus(PDO $conn, array $in): ?array
    {
        if (isset($in['status_id']) && $in['status_id'] !== '' && $in['status_id'] !== null) {
            $stmt = $conn->prepare("SELECT id, name, is_closed FROM problem_statuses WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$in['status_id']]);
        } elseif (isset($in['status']) && trim((string)$in['status']) !== '') {
            $stmt = $conn->prepare("SELECT id, name, is_closed FROM problem_statuses WHERE name = ? LIMIT 1");
            $stmt->execute([trim((string)$in['status'])]);
        } else {
            return null;
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('validation', 'invalid_field', 'Unknown problem status: ' . ($in['status'] ?? $in['status_id']));
        }
        return [(int)$row['id'], $row['name'], (int)$row['is_closed']];
    }

    /**
     * Resolve a problem priority by name or id. Explicit null/'' clears.
     *
     * @param array $in  the request: priority_id (null or '' clears) wins over priority (a name); neither returns null
     */
    private static function resolvePriority(PDO $conn, array $in): ?array
    {
        if (array_key_exists('priority_id', $in)) {
            if ($in['priority_id'] === '' || $in['priority_id'] === null) {
                return [null, null];
            }
            $stmt = $conn->prepare("SELECT id, name FROM problem_priorities WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$in['priority_id']]);
        } elseif (isset($in['priority']) && trim((string)$in['priority']) !== '') {
            $stmt = $conn->prepare("SELECT id, name FROM problem_priorities WHERE name = ? LIMIT 1");
            $stmt->execute([trim((string)$in['priority'])]);
        } else {
            return null;
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('validation', 'invalid_field', 'Unknown problem priority: ' . ($in['priority'] ?? $in['priority_id']));
        }
        return [(int)$row['id'], $row['name']];
    }

    // ------------------------------------------------------------------
    //  Reads for the AI tools (MCP expansion Wave 2 - problem_summary).
    //  Each takes a reader ['analyst_id' => int, 'company_scope' => ?int[]]
    //  and scopes itself: the reader's companies, narrowed by the key's,
    //  never widened (readerCompanySql()). A NULL company is the Default one.
    // ------------------------------------------------------------------

    /** PRB-00012 for problem 12 - the same number createProblem() stores. */
    public static function reference(int $id): string
    {
        return 'PRB-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
    }

    /** A problem id from "12", "PRB-12", "prb-00012"; 0 when it is not one. */
    public static function idFromReference(string $ref): int
    {
        return preg_match('/^\s*(?:prb-?)?0*(\d{1,9})\s*$/i', $ref, $m) ? (int)$m[1] : 0;
    }

    /**
     * Problems the reader may see whose title contains the words - for "the printer problem".
     *
     * @return array rows: id, reference, title, status, is_closed, is_known_error (open ones first, newest first, up to 10)
     */
    public static function findFor(PDO $conn, array $reader, string $words): array
    {
        $words = trim($words);
        if ($words === '') return [];
        [$cSql, $cArgs] = readerCompanySql($conn, $reader, 'p.tenant_id');
        $st = $conn->prepare("SELECT p.id, p.title, ps.name AS status, COALESCE(ps.is_closed, 0) AS is_closed, p.is_known_error
                                FROM problems p LEFT JOIN problem_statuses ps ON ps.id = p.status_id
                               WHERE p.title LIKE ? ESCAPE '\\\\'$cSql
                            ORDER BY COALESCE(ps.is_closed, 0), p.id DESC LIMIT 10");
        $st->execute(array_merge(['%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $words) . '%'], $cArgs));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['reference'] = self::reference((int)$r['id']);
        return $rows;
    }

    /** May this reader read this problem? Its company, within the reader's (and key's) companies. */
    public static function canRead(PDO $conn, array $reader, int $id): bool
    {
        if ($id <= 0) return false;
        [$cSql, $cArgs] = readerCompanySql($conn, $reader, 'p.tenant_id');
        $st = $conn->prepare("SELECT 1 FROM problems p WHERE p.id = ?$cSql");
        $st->execute(array_merge([$id], $cArgs));
        return (bool)$st->fetchColumn();
    }

    /**
     * One problem in full, or null when the reader may not see it.
     *
     * @return ?array the problem's fields (names, not ids), 'description_text', 'root_cause_text',
     *                'workaround_text' (plain text), 'tickets' (number, subject, status, is_closed,
     *                sensitivity - the reader's departments and companies only, open first),
     *                'ticket_count' (every linked ticket, so the AI can say "and 3 you cannot see"),
     *                'changes' (reference, title, status - the reader's companies only),
     *                'notes' (the newest three: who, when, plain text)
     */
    public static function summaryFor(PDO $conn, array $reader, int $id): ?array
    {
        if (!self::canRead($conn, $reader, $id)) return null;
        $st = $conn->prepare("SELECT p.id, p.problem_number, p.title, p.description, p.root_cause, p.workaround, p.is_known_error,
                                     ps.name AS status, COALESCE(ps.is_closed, 0) AS is_closed, pp.name AS priority,
                                     a.full_name AS assignee, p.created_datetime, p.updated_datetime, p.closed_datetime
                                FROM problems p
                           LEFT JOIN problem_statuses ps ON ps.id = p.status_id
                           LEFT JOIN problem_priorities pp ON pp.id = p.priority_id
                           LEFT JOIN analysts a ON a.id = p.assigned_analyst_id
                               WHERE p.id = ?");
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) return null;
        $plain = fn($html) => trim(preg_replace('/[ \t]+/', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", (string)$html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $p['reference'] = $p['problem_number'] ?: self::reference($id);
        $p['description_text'] = $plain($p['description']);
        $p['root_cause_text'] = $plain($p['root_cause']);
        $p['workaround_text'] = $plain($p['workaround']);
        unset($p['description'], $p['root_cause'], $p['workaround']);

        // Seeing a problem does not mean seeing every ticket on it: the department rule and
        // the reader's companies apply to each ticket, as on the ticket list.
        require_once __DIR__ . '/../ticket_department_scope.php';
        require_once __DIR__ . '/../ticket_sensitivity.php';
        [$dSql, $dArgs] = ticketDepartmentScopeSql($conn, (int)$reader['analyst_id'], 't');
        [$tSql, $tArgs] = readerCompanySql($conn, $reader, 't.tenant_id');
        $sens = ticketSensitivityReady($conn) ? 't.sensitivity' : "'normal'";
        $tk = $conn->prepare("SELECT t.id, t.ticket_number, t.subject, ts.name AS status, COALESCE(ts.is_closed, 0) AS is_closed, $sens AS sensitivity
                                FROM problem_tickets x JOIN tickets t ON t.id = x.ticket_id
                           LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                               WHERE x.problem_id = ? AND t.deleted_datetime IS NULL$dSql$tSql
                            ORDER BY COALESCE(ts.is_closed, 0), t.created_datetime DESC LIMIT 25");
        $tk->execute(array_merge([$id], $dArgs, $tArgs));
        $p['tickets'] = $tk->fetchAll(PDO::FETCH_ASSOC);
        $n = $conn->prepare("SELECT COUNT(*) FROM problem_tickets x JOIN tickets t ON t.id = x.ticket_id WHERE x.problem_id = ? AND t.deleted_datetime IS NULL");
        $n->execute([$id]);
        $p['ticket_count'] = (int)$n->fetchColumn();

        [$cSql, $cArgs] = readerCompanySql($conn, $reader, 'c.tenant_id');
        $ch = $conn->prepare("SELECT c.id, c.title, cs.name AS status
                                FROM change_relations r JOIN changes c ON c.id = r.change_id
                           LEFT JOIN change_statuses cs ON cs.id = c.status_id
                               WHERE r.related_type = 'problem' AND r.related_id = ?$cSql
                            ORDER BY c.id DESC LIMIT 10");
        $ch->execute(array_merge([$id], $cArgs));
        $p['changes'] = array_map(fn($r) => $r + ['reference' => 'CHG-' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT)], $ch->fetchAll(PDO::FETCH_ASSOC));

        $nt = $conn->prepare("SELECT a.full_name AS author, n.created_datetime, n.note
                                FROM problem_notes n LEFT JOIN analysts a ON a.id = n.analyst_id
                               WHERE n.problem_id = ? ORDER BY n.created_datetime DESC, n.id DESC LIMIT 3");
        $nt->execute([$id]);
        $p['notes'] = array_map(fn($r) => ['author' => $r['author'], 'created_datetime' => $r['created_datetime'], 'text' => $plain($r['note'])], $nt->fetchAll(PDO::FETCH_ASSOC));
        return $p;
    }

    /** Validate an analyst id (active); returns full_name. */
    private static function resolveAnalyst(PDO $conn, int $analystId): string
    {
        $stmt = $conn->prepare("SELECT full_name FROM analysts WHERE id = ? AND is_active = 1");
        $stmt->execute([$analystId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            throw new ServiceError('validation', 'invalid_field', "Unknown or inactive analyst id: {$analystId}");
        }
        return $name;
    }
}
