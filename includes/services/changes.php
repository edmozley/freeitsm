<?php
/**
 * ChangesService — the shared write rules for Change Management: create/update
 * a change (with the per-field audit trail + the change.approved workflow
 * event), delete, comments (append/remove), and the CAB roster + voting
 * (with the auto-transition into Approved / back to Draft).
 *
 * Shared by the UI endpoints (api/change-management/*.php) and the REST API
 * (api/v1/resources/changes.php). Each adapter distils its caller into an
 * ActorContext + canonical input; this layer validates + writes and returns the
 * affected id(s) / a small result array, or throws ServiceError. It never emits
 * HTTP.
 *
 * Canonical behaviour = the API resource's, so the API stays byte-identical
 * while the UI's looser writes converge to it:
 *   - people (Requester/Assigned To/Approver) are audited by NAME, not raw id;
 *   - a category_id change is audited (the UI only audited the legacy free-text
 *     category);
 *   - the creation audit reads "Created as <status>" (was hard-coded "Draft");
 *   - lookups are strict (unknown name/id → 422 rather than a silent fall-back);
 *   - analysts must exist and be active; dates are validated;
 *   - a missing change / comment is a 404 (was a silent success).
 *
 * Two UI conveniences map onto the same methods: the single-field inline edit
 * (update_field.php) is just updateChange() with one key, and delete_comment.php
 * deletes unscoped (no change id) via the optional $changeId argument.
 *
 * TENANCY (Phase 3) — changes are company-scoped like problems. Every by-id
 * write goes through loadJoined(), which gates on the actor's company scope
 * (ctx->companyScope; null = all companies) and 404s a change outside scope
 * (NULL tenant_id normalises to the Default company). The "acting company" for
 * a create is resolved by the adapter (the API's explicit company_id / key
 * default, the UI's active company) and passed in as $tenantId, like actorId.
 * All no-ops at N=1 (isMultiTenant() false).
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../changes/approvals.php';
require_once __DIR__ . '/../changes/revisions.php';
require_once __DIR__ . '/../rbac.php';   // analystMayAct() - "Choose approvers" (#180 Part 3)
require_once __DIR__ . '/../changes/templates.php';
require_once __DIR__ . '/../changes/risk_policy.php';
require_once __DIR__ . '/checklists.php';           // a template's checklist copied onto a new change (GH #558)
require_once __DIR__ . '/../changes/completion_checks.php';   // GH #652: completion checks by change type
require_once __DIR__ . '/../contract_party.php';   // contractTenantOf() - the change move (#390)
require_once __DIR__ . '/tasks.php';               // TasksService::assertCanWrite() - the change move (#390)
require_once __DIR__ . '/../search/records.php';  // Global Search: keep the change's corpus row current
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';

class ChangesService
{
    // ======================================================================
    //  Changes
    // ======================================================================

    /**
     * Create a change in the given (adapter-resolved) company. Returns the new id.
     * The adapter has already resolved + scope-checked $tenantId.
     *
     * @param array $in  title (required), lookups as name or <key>_id, category_id, people ids, dates, text bodies, risk, cab_*
     */
    public static function createChange(PDO $conn, ActorContext $ctx, int $tenantId, array $in): int
    {
        [$changeId, $after] = self::inTransaction($conn, fn() => self::applyCreate($conn, $ctx, $tenantId, $in));
        searchIndexRecordSafe($conn, SEARCH_SOURCE_CHANGE, (int)$changeId);
        self::afterCommit($after);
        return $changeId;
    }

    /**
     * createChange()'s work, inside its transaction. Returns [the new id, the events to
     * fire once it has committed].
     *
     * @param array $in  as createChange()
     */
    private static function applyCreate(PDO $conn, ActorContext $ctx, int $tenantId, array $in): array
    {
        self::assertCanWrite($conn, $ctx);
        // The risk policy new assessments in this company use (#246).
        $policy = ChangeRiskPolicy::current($conn, $tenantId);
        // Raised from an approved template (#180 §8): the version must be approved and usable
        // by this person; its fields fill in whatever the request leaves out.
        $templateVersion = null;
        if (!empty($in['template_version_id'])) {
            $templateVersion = ChangeTemplates::version($conn, (int)$in['template_version_id']);
            if (!$templateVersion || $templateVersion['state'] !== 'approved' || $templateVersion['retired_datetime'] !== null
                || !ChangeTemplates::mayUse($conn, $templateVersion['content'], $ctx->actorId)) {
                throw new ServiceError('validation', 'invalid_field', t('change-management.templates.not_usable'));
            }
            // A template's ratings belong to the policy they were given under: on another
            // scale a 4 is not the same 4, so they are left for the analyst to rate (#246).
            $ratingsFit = ChangeTemplates::riskPolicyMatches($templateVersion['content'], $policy['version_id']);
            foreach ($templateVersion['content']['values'] ?? [] as $col => $val) {
                if (!$ratingsFit && in_array($col, ['risk_likelihood', 'risk_impact_score'], true)) continue;
                if (!array_key_exists($col, $in) && $val !== null && $val !== '') $in[$col] = $val;
            }
        }
        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') {
            throw new ServiceError('validation', 'missing_field', "'title' is required.");
        }
        $actorId = $ctx->actorId;

        // Lookups: explicit (strict) or the module defaults.
        $type   = self::resolveLookup($conn, $in, 'change_type', 'change_types') ?? self::lookupDefault($conn, 'change_types');
        $status = self::resolveLookup($conn, $in, 'status', 'change_statuses', 'is_closed');
        if ($status === null) {
            $d = self::lookupDefault($conn, 'change_statuses');
            $status = [$d[0], $d[1], 0];
        }
        $statusStage = self::stageOf($conn, $status[0]);
        $priority = self::resolveLookup($conn, $in, 'priority', 'change_priorities') ?? self::lookupDefault($conn, 'change_priorities');
        $impact   = self::resolveLookup($conn, $in, 'impact', 'change_impacts') ?? self::lookupDefault($conn, 'change_impacts');

        $categoryId = null;
        if (isset($in['category_id']) && $in['category_id'] !== '' && $in['category_id'] !== null) {
            $categoryId = (int)$in['category_id'];
            $cStmt = $conn->prepare("SELECT id FROM change_categories WHERE id = ?");
            $cStmt->execute([$categoryId]);
            if (!$cStmt->fetchColumn()) {
                throw new ServiceError('validation', 'invalid_field', "Unknown category id: {$categoryId}");
            }
        }

        $people = [];
        foreach (['requester_id', 'assigned_to_id', 'approver_id'] as $field) {
            $people[$field] = null;
            if (isset($in[$field]) && $in[$field] !== '' && $in[$field] !== null) {
                $people[$field] = (int)$in[$field];
                self::resolveAnalyst($conn, $people[$field]);
            }
        }

        $dates = [];
        foreach (['work_start_at' => 'work_start_datetime', 'work_end_at' => 'work_end_datetime',
                  'outage_start_at' => 'outage_start_datetime', 'outage_end_at' => 'outage_end_datetime',
                  'pir_actual_start_at' => 'pir_actual_start', 'pir_actual_end_at' => 'pir_actual_end'] as $key => $col) {
            $dates[$col] = isset($in[$key]) && $in[$key] !== '' && $in[$key] !== null
                ? self::parseDate((string)$in[$key], $key) : null;
        }

        $riskLikelihood = ChangeRiskPolicy::rating($in['risk_likelihood'] ?? null, 'risk_likelihood', $policy['content'], 'likelihood');
        $riskImpact     = ChangeRiskPolicy::rating($in['risk_impact_score'] ?? null, 'risk_impact_score', $policy['content'], 'impact');
        [$riskScore, $riskLevel] = ChangeRiskPolicy::assess($policy['content'], $riskLikelihood, $riskImpact);

        $cabRequired = !empty($in['cab_required']) ? 1 : 0;
        // "Choose approvers" (#180 Part 3): where Settings restricts it, somebody without
        // the permission can still raise a change - with nobody chosen to approve it.
        if (($cabRequired || $people['approver_id'] !== null)
            && !analystMayAct($conn, $actorId, Cap::CHANGES_CHOOSE_APPROVERS)) {
            throw new ServiceError('forbidden', 'forbidden', t('change-management.approval.cannot_choose_approvers'));
        }
        $cabType = $in['cab_approval_type'] ?? 'all';
        if (!in_array($cabType, ['all', 'majority'], true)) {
            $cabType = 'all';
        }

        $text = function ($key) use ($in) {
            $v = trim((string)($in[$key] ?? ''));
            return $v === '' ? null : $v;
        };

        $ins = $conn->prepare(
            "INSERT INTO changes (
                tenant_id, title, change_type_id, status_id, priority_id, impact_id, category, category_id,
                requester_id, assigned_to_id, approver_id,
                work_start_datetime, work_end_datetime, outage_start_datetime, outage_end_datetime,
                description, reason_for_change, risk_evaluation, test_plan, rollback_plan,
                post_implementation_review, risk_likelihood, risk_impact_score, risk_score, risk_level,
                pir_actual_start, pir_actual_end, pir_lessons_learned, pir_follow_up,
                cab_required, cab_approval_type, created_by_id, created_datetime, modified_datetime,
                approval_datetime
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(),
                IF(?, UTC_TIMESTAMP(), NULL))"
        );
        $ins->execute([
            $tenantId, $title, $type[0], $status[0], $priority[0], $impact[0], $text('category'), $categoryId,
            $people['requester_id'], $people['assigned_to_id'], $people['approver_id'],
            $dates['work_start_datetime'], $dates['work_end_datetime'],
            $dates['outage_start_datetime'], $dates['outage_end_datetime'],
            $text('description'), $text('reason_for_change'), $text('risk_evaluation'),
            $text('test_plan'), $text('rollback_plan'), $text('post_implementation_review'),
            $riskLikelihood, $riskImpact, $riskScore, $riskLevel,
            $dates['pir_actual_start'], $dates['pir_actual_end'],
            $text('pir_lessons_learned'), $text('pir_follow_up'),
            $cabRequired, $cabType, $actorId,
            $statusStage === 'approved' ? 1 : 0,
        ]);
        $changeId = (int)$conn->lastInsertId();
        // Rated now: under the policy in use now, for ever. The built-in is NULL, as it was.
        if ($policy['version_id'] !== null && ($riskLikelihood !== null || $riskImpact !== null)) {
            $conn->prepare("UPDATE changes SET risk_policy_version_id = ? WHERE id = ?")->execute([$policy['version_id'], $changeId]);
        }

        self::auditWrite($conn, $changeId, $actorId, 'status_change', 'Status', null, 'Created as ' . ($status[1] ?? 'Draft'));

        // A change created now has complete text history from its first save, so it
        // never needs a baseline (includes/changes/revisions.php).
        foreach (ChangeRevisions::FIELDS as $field => $_) {
            if ($text($field) !== null) {
                ChangeRevisions::write($conn, $changeId, $field, $text($field), $actorId ?: null, $ctx->source);
            }
        }

        $event = [
            'change' => [
                'id'             => $changeId,
                'title'          => $title,
                'status_id'      => $status[0],
                'priority_id'    => $priority[0],
                'type_id'        => $type[0],
                'risk'           => $riskLevel,
                'assigned_to_id' => $people['assigned_to_id'],
                'company_id'     => $tenantId,
            ],
        ];
        $after = [function () use ($event) {
            try {
                WorkflowEngine::dispatch('change.created', $event);
            } catch (Exception $wfEx) {
                error_log('Workflow dispatch error in change service (created): ' . $wfEx->getMessage());
            }
        }];

        // Created straight into an approval stage: the record starts there too. Into
        // awaiting opens a round; into approved is a hand-set approval, recorded as such.
        // Enforce mode: a change cannot be created straight into an approved-or-later
        // stage (POST /changes into Completed was a way round), and a change created
        // straight into awaiting must have somebody who can decide it. Thrown inside the
        // transaction, so the INSERT goes too.
        $cfg = changeApprovalSettings($conn);
        if ($templateVersion) {
            $conn->prepare("UPDATE changes SET template_version_id = ? WHERE id = ?")->execute([(int)$templateVersion['id'], $changeId]);
            // GH #558: the template's approved version names a checklist - the change starts with a copy.
            // TRAP: inside the create transaction on purpose - a change that fails to save leaves no
            // orphan checklist. A checklist template since deactivated is still copied (the version
            // approved it); one deleted outright is skipped (attach throws not_found, caught here).
            $chkId = (int)($templateVersion['content']['checklist_template_id'] ?? 0);
            if ($chkId > 0 && ChecklistsService::changeChecklistsReady($conn)) {
                try {
                    ChecklistsService::attachTemplateToChange($conn, $ctx, $changeId, $chkId, true);
                } catch (ServiceError $e) {
                    error_log('[changes] change ' . $changeId . ' template checklist ' . $chkId . ': ' . $e->getMessage());
                }
            }
        }
        // GH #652: created straight into the Done stage (REST can) - judged like any other
        // move into it, after the INSERT and the template's checklist, inside the transaction.
        if ($statusStage === 'done') {
            changeCompletionAssert($conn, $changeId);
        }
        // A standard change created straight into an approval stage, its recipe untouched:
        // pre-authorised by the template's own approval (§8).
        if ($templateVersion && in_array($statusStage, ['awaiting', 'approved', 'implementing', 'done'], true)) {
            $pre = self::preAuthorise($conn, $changeId, $statusStage, $actorId, $cfg);
            if ($pre) {
                $after = array_merge($after, $pre);
                return [$changeId, $after];
            }
        }
        changeApprovalGuardMove(null, ['name' => $status[1], 'stage' => $statusStage], $cfg);
        if ($statusStage === 'awaiting' || $statusStage === 'approved') {
            $fresh = self::rawRow($conn, $changeId);
            if ($statusStage === 'awaiting') {
                changeApprovalGuardSubmit($fresh, [], $cfg);
                $roundId = changeApprovalOpenRound($conn, $fresh, self::routeFor($conn, $fresh), $actorId ?: null, $cfg);
                $after[] = self::roundEvent($conn, 'change.submitted', $fresh, $roundId);
            } else {
                changeApprovalRecordApproved($conn, $fresh, 'manual', $actorId ?: null, null, $cfg);
            }
        }

        return [$changeId, $after];
    }

    /**
     * Apply a partial set of updates to a change (a full-form save just sends
     * every key). Writes the UI's exact per-field audit rows, recomputes risk,
     * and fires change.approved on a genuine manual transition into Approved.
     * Returns void; the adapter reloads for its response.
     *
     * @param int $changeId  the change to update
     * @param array $in  the fields to change, same keys as createChange(); absent keys are left alone
     * @param array $opts  ['handover_from' => analyst id] - only analystReassignLive(), an administrator
     *                      handing a leaver's work on: the assignee may move off THAT analyst even
     *                      while the change's own people are fixed (see the TRAP in applyUpdate)
     */
    public static function updateChange(PDO $conn, ActorContext $ctx, int $changeId, array $in, array $opts = []): void
    {
        $after = self::inTransaction($conn, fn() => self::applyUpdate($conn, $ctx, $changeId, $in, $opts));
        searchIndexRecordSafe($conn, SEARCH_SOURCE_CHANGE, $changeId);
        self::afterCommit($after);
    }

    /**
     * updateChange()'s work, inside its transaction and holding the change's row lock.
     * Returns the events to fire once it has committed.
     *
     * @param int $changeId  as updateChange()
     * @param array $in  as updateChange()
     */
    private static function applyUpdate(PDO $conn, ActorContext $ctx, int $changeId, array $in, array $opts = []): array
    {
        self::assertCanWrite($conn, $ctx);
        self::lockRow($conn, $changeId);
        $current = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
        if (!$in) {
            throw new ServiceError('validation', 'missing_field', 'No fields to update.');
        }
        $actorId = $ctx->actorId;

        $updates = [];
        $args    = [];
        $audits  = [];   // [actionType, label, old, new]

        $auditVal = function ($v) {
            $s = ($v === null || $v === '') ? '(empty)' : (string)$v;
            return strlen($s) > 200 ? substr($s, 0, 200) . '...' : $s;
        };
        $queueAudit = function (string $label, $old, $new, string $actionType = 'field_change') use (&$audits, $auditVal) {
            $audits[] = [$actionType, $label, $auditVal($old), $auditVal($new)];
        };

        if (array_key_exists('title', $in)) {
            $title = trim((string)$in['title']);
            if ($title === '') {
                throw new ServiceError('validation', 'invalid_field', "'title' cannot be empty.");
            }
            if ($title !== $current['title']) {
                $updates[] = 'title = ?';
                $args[]    = $title;
                $queueAudit('Title', $current['title'], $title);
            }
        }

        $newStatusId = null;
        $oldStage = $current['status_stage'];
        foreach ([
            ['change_type', 'change_types',      'change_type_id', 'Type',     'type_name'],
            ['status',      'change_statuses',   'status_id',      'Status',   'status_name'],
            ['priority',    'change_priorities', 'priority_id',    'Priority', 'priority_name'],
            ['impact',      'change_impacts',    'impact_id',      'Impact',   'impact_name'],
        ] as [$key, $table, $col, $label, $currentNameKey]) {
            $res = self::resolveLookup($conn, $in, $key, $table);
            if ($res === null || $res[0] === ((int)($current[$col] ?? 0) ?: null)) {
                continue;
            }
            $updates[] = "$col = ?";
            $args[]    = $res[0];
            $queueAudit($label, $current[$currentNameKey], $res[1], $key === 'status' ? 'status_change' : 'field_change');
            if ($key === 'status') {
                $newStatusId = $res[0];
            }
        }

        if (array_key_exists('category_id', $in)) {
            $newCatId = ($in['category_id'] === '' || $in['category_id'] === null) ? null : (int)$in['category_id'];
            $newCatName = null;
            if ($newCatId !== null) {
                $cStmt = $conn->prepare("SELECT name FROM change_categories WHERE id = ?");
                $cStmt->execute([$newCatId]);
                $newCatName = $cStmt->fetchColumn();
                if ($newCatName === false) {
                    throw new ServiceError('validation', 'invalid_field', "Unknown category id: {$newCatId}");
                }
            }
            if ($newCatId !== ($current['category_id'] !== null ? (int)$current['category_id'] : null)) {
                $updates[] = 'category_id = ?';
                $args[]    = $newCatId;
                $queueAudit('Category', $current['category_name'], $newCatName);
            }
        }
        if (array_key_exists('category', $in)) {
            $newCat = trim((string)$in['category']) ?: null;
            if ($newCat !== $current['category']) {
                $updates[] = 'category = ?';
                $args[]    = $newCat;
                $queueAudit('Category', $current['category'], $newCat);
            }
        }

        foreach ([
            'requester_id'   => ['Requester',   'requester_name'],
            'assigned_to_id' => ['Assigned To', 'assigned_to_name'],
            'approver_id'    => ['Approver',    'approver_name'],
        ] as $field => [$label, $currentNameKey]) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            $newId = ($in[$field] === '' || $in[$field] === null) ? null : (int)$in[$field];
            $newName = $newId !== null ? self::resolveAnalyst($conn, $newId) : null;
            if ($newId !== ($current[$field] !== null ? (int)$current[$field] : null)) {
                $updates[] = "$field = ?";
                $args[]    = $newId;
                $queueAudit($label, $current[$currentNameKey], $newName);
            }
        }

        foreach ([
            'work_start_at'       => ['work_start_datetime',    'Work Start'],
            'work_end_at'         => ['work_end_datetime',      'Work End'],
            'outage_start_at'     => ['outage_start_datetime',  'Outage Start'],
            'outage_end_at'       => ['outage_end_datetime',    'Outage End'],
            'pir_actual_start_at' => ['pir_actual_start',       'PIR Actual Start'],
            'pir_actual_end_at'   => ['pir_actual_end',         'PIR Actual End'],
        ] as $key => [$col, $label]) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $newVal = ($in[$key] === null || $in[$key] === '') ? null : self::parseDate((string)$in[$key], $key);
            if ($newVal !== $current[$col]) {
                $updates[] = "$col = ?";
                $args[]    = $newVal;
                $queueAudit($label, $current[$col], $newVal);
            }
        }

        // Longtext bodies. Too long for change_audit, so each changed one keeps its
        // WHOLE new value as a revision instead (written after the UPDATE, below), and
        // the audit trail gets a one-line summary pointing at it.
        $changedLong = [];
        foreach (ChangeRevisions::FIELDS as $field => $_) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            $newVal = trim((string)$in[$field]) ?: null;
            if ($newVal !== $current[$field]) {
                $updates[] = "$field = ?";
                $args[]    = $newVal;
                $changedLong[$field] = $newVal;
            }
        }

        // Risk inputs — recompute score + level from the merged pair, under a policy (#246).
        //
        // A change keeps the policy version it was rated under. Its ratings are judged on
        // THAT scale while it stays there; sending the same ratings back (every full-form
        // save does) is not a re-assessment. Sending different ones - or risk_reassess -
        // when the change is on an older version re-assesses it under the current policy,
        // and then both ratings are needed: one new number beside one old one means nothing.
        $riskTouched = array_key_exists('risk_likelihood', $in) || array_key_exists('risk_impact_score', $in);
        if ($riskTouched) {
            $oldLikelihood = $current['risk_likelihood'] !== null ? (int)$current['risk_likelihood'] : null;
            $oldImpact     = $current['risk_impact_score'] !== null ? (int)$current['risk_impact_score'] : null;
            $policy        = ChangeRiskPolicy::current($conn, $current['tenant_id'] !== null ? (int)$current['tenant_id'] : null);
            $oldVersion    = isset($current['risk_policy_version_id']) && $current['risk_policy_version_id'] !== null ? (int)$current['risk_policy_version_id'] : null;
            $rated         = $oldLikelihood !== null || $oldImpact !== null;
            $asSent = static function ($v, ?int $old): bool {
                return ($v === null || $v === '') ? $old === null : (is_numeric($v) && (int)$v === $old);
            };
            $same = (!array_key_exists('risk_likelihood', $in) || $asSent($in['risk_likelihood'], $oldLikelihood))
                 && (!array_key_exists('risk_impact_score', $in) || $asSent($in['risk_impact_score'], $oldImpact));
            $newVersion = $oldVersion;
            if ($rated && $oldVersion !== $policy['version_id']) {
                if ($same && empty($in['risk_reassess'])) {
                    $riskTouched = false;   // untouched: it stays on the scale it was rated on
                } else {
                    if (!array_key_exists('risk_likelihood', $in) || !array_key_exists('risk_impact_score', $in)) {
                        throw new ServiceError('validation', 'invalid_field', t('change-management.risk_policy.err_reassess_both'));
                    }
                    $newVersion = $policy['version_id'];
                }
            } elseif (!$rated) {
                $newVersion = $policy['version_id'];   // a first rating uses the policy in use now
            }
        }
        if ($riskTouched) {
            $scale = ChangeRiskPolicy::content($conn, $newVersion);
            $newLikelihood = array_key_exists('risk_likelihood', $in)
                ? ChangeRiskPolicy::rating($in['risk_likelihood'], 'risk_likelihood', $scale, 'likelihood')
                : $oldLikelihood;
            $newImpact = array_key_exists('risk_impact_score', $in)
                ? ChangeRiskPolicy::rating($in['risk_impact_score'], 'risk_impact_score', $scale, 'impact')
                : $oldImpact;
            [$newScore, $newLevel] = ChangeRiskPolicy::assess($scale, $newLikelihood, $newImpact);
            if ($newLikelihood === null && $newImpact === null) $newVersion = null;   // nothing rated: no scale to remember

            if ($newVersion !== $oldVersion && ChangeRiskPolicy::ready($conn)) {
                $updates[] = 'risk_policy_version_id = ?';
                $args[]    = $newVersion;
                $queueAudit('Risk Policy', ChangeRiskPolicy::describeVersion($conn, $oldVersion), ChangeRiskPolicy::describeVersion($conn, $newVersion));
            }
            if ($newLikelihood !== $oldLikelihood) {
                $updates[] = 'risk_likelihood = ?';
                $args[]    = $newLikelihood;
                $queueAudit('Risk Likelihood', $oldLikelihood, $newLikelihood);
            }
            if ($newImpact !== $oldImpact) {
                $updates[] = 'risk_impact_score = ?';
                $args[]    = $newImpact;
                $queueAudit('Risk Impact Score', $oldImpact, $newImpact);
            }
            // A re-assessment can keep both numbers and still change the result: the matrix moved.
            if ($newLikelihood !== $oldLikelihood || $newImpact !== $oldImpact || $newVersion !== $oldVersion) {
                if ($newLevel !== $current['risk_level']) {
                    $queueAudit('Risk Level', $current['risk_level'], $newLevel);
                }
                $updates[] = 'risk_score = ?';
                $args[]    = $newScore;
                $updates[] = 'risk_level = ?';
                $args[]    = $newLevel;
            }
        }

        if (array_key_exists('pir_was_successful', $in)) {
            $newVal = ($in['pir_was_successful'] === null || $in['pir_was_successful'] === '') ? null : (int)(bool)$in['pir_was_successful'];
            $oldVal = $current['pir_was_successful'] !== null ? (int)$current['pir_was_successful'] : null;
            if ($newVal !== $oldVal) {
                $updates[] = 'pir_was_successful = ?';
                $args[]    = $newVal;
                $queueAudit('PIR Successful', $oldVal, $newVal);
            }
        }
        if (array_key_exists('cab_required', $in)) {
            $newVal = !empty($in['cab_required']) ? 1 : 0;
            if ($newVal !== (int)$current['cab_required']) {
                $updates[] = 'cab_required = ?';
                $args[]    = $newVal;
                $queueAudit('CAB Required', (int)$current['cab_required'], $newVal);
            }
        }
        if (array_key_exists('cab_approval_type', $in)) {
            $newVal = in_array($in['cab_approval_type'], ['all', 'majority'], true) ? $in['cab_approval_type'] : 'all';
            if ($newVal !== $current['cab_approval_type']) {
                $updates[] = 'cab_approval_type = ?';
                $args[]    = $newVal;
                $queueAudit('CAB Approval Type', $current['cab_approval_type'], $newVal);
            }
        }

        if (!$updates) {
            return []; // idempotent — nothing to write
        }

        // ---- Who approves (#180 Part 1 §9, Part 3) --------------------------------
        $cfg = changeApprovalSettings($conn);
        $targetStage = $newStatusId !== null ? self::stageOf($conn, $newStatusId) : $oldStage;
        $setupTouched =
            (array_key_exists('cab_required', $in) && (!empty($in['cab_required']) ? 1 : 0) !== (int)$current['cab_required'])
            || (array_key_exists('cab_approval_type', $in)
                && (in_array($in['cab_approval_type'], ['all', 'majority'], true) ? $in['cab_approval_type'] : 'all') !== $current['cab_approval_type'])
            || (array_key_exists('approver_id', $in)
                && (($in['approver_id'] === '' || $in['approver_id'] === null) ? null : (int)$in['approver_id'])
                   !== ($current['approver_id'] !== null ? (int)$current['approver_id'] : null));
        if ($setupTouched && !analystMayAct($conn, $actorId, Cap::CHANGES_CHOOSE_APPROVERS)) {
            throw new ServiceError('forbidden', 'forbidden', t('change-management.approval.cannot_choose_approvers'));
        }
        if ($cfg['enforce']) {
            // The approval set-up is fixed once submitted: changing who approves after
            // the votes have started is a way round the vote. Withdrawing to Draft in
            // the same save is how it is changed.
            if ($setupTouched && $oldStage !== 'draft' && $oldStage !== null && $targetStage !== 'draft') {
                throw new ServiceError('conflict', 'approval_locked', t('change-management.approval.locked'));
            }
            // TRAP: so are the change's OWN people (requester, assignee - whichever Settings ->
            // Approvals counts), when they may not approve their own change. Independence is
            // judged on the people as they stand, so without this one of them could hand the
            // requester to a colleague, vote as "independent", and hand it back. Withdrawing to
            // Draft, as for the set-up, ends the round - the change is then approved afresh.
            if (!$cfg['own_allowed'] && $oldStage !== 'draft' && $oldStage !== null && $targetStage !== 'draft') {
                foreach ($cfg['own_people'] as $who) {
                    $col = CHANGE_APPROVAL_OWN_CHOICES[$who] ?? null;
                    if (!$col || !array_key_exists($col, $in)) continue;
                    $newId = ($in[$col] === '' || $in[$col] === null) ? null : (int)$in[$col];
                    $oldId = $current[$col] !== null ? (int)$current[$col] : null;
                    if ($newId === $oldId) continue;
                    // The one way through: an administrator handing a LEAVER's work on moves the
                    // assignee off that analyst. Not a way round the vote: the leaver is not coming
                    // back to it, and it is refused when the person taking over has already voted
                    // in this round (they would be one of its own people with a counted vote).
                    $handover = isset($opts['handover_from']) && $col === 'assigned_to_id'
                              && $oldId !== null && $oldId === (int)$opts['handover_from'];
                    if ($handover && $newId !== null) {
                        $open = changeApprovalCurrent($conn, $changeId);
                        if ($open) {
                            $v = $conn->prepare("SELECT 1 FROM change_approval_votes WHERE approval_id = ? AND analyst_id = ? LIMIT 1");
                            $v->execute([(int)$open['id'], $newId]);
                            if ($v->fetchColumn()) $handover = false;
                        }
                    }
                    if (!$handover) {
                        throw new ServiceError('conflict', 'approval_locked', t('change-management.approval.people_locked'));
                    }
                }
            }
            // The guard on the move itself runs after the save (below), still inside this
            // transaction: a standard change is judged on the fields as they will stand.
        }
        // GH #558: Settings -> Approvals "Checklist steps must be answered before a change is
        // completed" (off by default). Only the move INTO the done stage is checked - a change
        // already done stays editable. A failed step counts as answered: it never blocks.
        if ($targetStage === 'done' && $oldStage !== 'done' && $cfg['checklist_required']) {
            ChecklistsService::assertChangeCompletionAllowed($conn, $changeId, true);
        }

        // Entering the approved stage by hand is an approval, so it records when (F1).
        // Without the stamp Watchtower counted a hand-approved change as awaiting for
        // ever, and a Projects "change approved" gate never ticked. Moving back from
        // implementing/done to approved is not a new approval, so it keeps the old date.
        $newStage = $newStatusId !== null ? self::stageOf($conn, $newStatusId) : $oldStage;
        $becameApproved = $newStatusId !== null && $newStage === 'approved'
            && !in_array($oldStage, ['approved', 'implementing', 'done'], true);
        if ($becameApproved) {
            $updates[] = 'approval_datetime = UTC_TIMESTAMP()';
        }

        $updates[] = 'modified_datetime = UTC_TIMESTAMP()';
        $args[]    = $changeId;
        $conn->prepare('UPDATE changes SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($args);

        foreach ($audits as [$actionType, $label, $old, $new]) {
            self::auditWrite($conn, $changeId, $actorId, $actionType, $label, $old, $new);
        }

        // The full text of every changed long field, in this same transaction: the
        // UPDATE and its revisions commit together or not at all.
        foreach ($changedLong as $field => $newVal) {
            ChangeRevisions::ensureBaseline($conn, $changeId, $field, $current[$field]);
            $revId = ChangeRevisions::write($conn, $changeId, $field, $newVal, $actorId ?: null, $ctx->source);
            self::auditWrite($conn, $changeId, $actorId, ChangeRevisions::AUDIT_ACTION,
                ChangeRevisions::FIELDS[$field][1], null, 'Revision #' . $revId);
        }

        // GH #652: the type's completion checks, for a move INTO the Done stage - after the
        // UPDATE so the change is judged as it will stand (a rating set in this same save
        // counts), still inside the transaction so a refusal rolls the save back.
        if ($targetStage === 'done' && $oldStage !== 'done') {
            changeCompletionAssert($conn, $changeId);
        }

        // ---- The approval round follows the change (#180 Part 1) -----------------
        // In every mode the record is kept: rounds open on submission, close when the
        // change goes back, and a hand-set Approved is recorded as exactly that. What
        // the settings change is only whether an edit WITHDRAWS an approval (§6).
        $fresh = self::rawRow($conn, $changeId);
        $round = changeApprovalCurrent($conn, $changeId);
        $who = self::actorName($conn, $ctx);
        $after = [];

        // A standard change leaving Draft with its recipe untouched is pre-authorised by its
        // template's approval (§8), before the guard judges the move.
        $preAuthorised = false;
        if ($newStatusId !== null && $oldStage === 'draft' && !empty($fresh['template_version_id'])
            && in_array($newStage, ['awaiting', 'approved', 'implementing', 'done'], true)) {
            $pre = self::preAuthorise($conn, $changeId, $newStage, $actorId, $cfg);
            if ($pre) {
                $after = array_merge($after, $pre);
                $preAuthorised = true;
                $round = null;
            }
        }
        // TRAP: the guard. After the save so a template change is judged as it will stand;
        // still inside the transaction, so a refusal rolls the save back with it.
        if ($cfg['enforce'] && $newStatusId !== null && !$preAuthorised) {
            changeApprovalGuardMove(changeApprovalCurrent($conn, $changeId),
                ['name' => self::statusName($conn, $newStatusId), 'stage' => $targetStage], $cfg);
        }

        if (!$preAuthorised && $newStatusId !== null && $newStage !== $oldStage) {
            if ($newStage === 'awaiting') {
                // Submitted, or resubmitted by hand: a new request, so a standing
                // approval is superseded and the vote starts again (F2 - votes used to
                // survive on the member rows, so an old required Reject sent the
                // resubmitted change straight back to Draft on the next vote).
                changeApprovalGuardSubmit($fresh, self::requiredCabIds($conn, $changeId), $cfg);
                if ($round) {
                    changeApprovalClose($conn, (int)$round['id'], $round['state'] === 'open' ? 'withdrawn' : 'superseded', "Resubmitted by {$who}");
                }
                self::clearCabVotes($conn, $changeId, $actorId);
                $roundId = changeApprovalOpenRound($conn, $fresh, self::routeFor($conn, $fresh), $actorId ?: null, $cfg);
                $after[] = self::roundEvent($conn, $round ? 'change.resubmitted' : 'change.submitted', $fresh, $roundId, "Submitted by {$who}");
                $round = null;
            } elseif ($becameApproved) {
                // Approved by hand. Allowed in Record mode, and recorded as exactly that:
                // a 'manual' round, attributed, so the history never shows a vote that
                // did not happen.
                if ($round) {
                    changeApprovalClose($conn, (int)$round['id'], $round['state'] === 'open' ? 'withdrawn' : 'superseded', "Approved by hand by {$who}");
                }
                changeApprovalRecordApproved($conn, $fresh, 'manual', $actorId ?: null, null, $cfg);
                $round = null;
            } elseif ($round && ($round['state'] === 'open' || $newStage === 'draft')
                      // An emergency change goes ahead while its decision is pending: its
                      // round stays open into Implementing and Done (§8, Emergency).
                      && !($round['route'] === 'emergency' && $round['state'] === 'open'
                           && in_array($newStage, ['implementing', 'done'], true))) {
                // Back to Draft, stopped, or moved past the decision by hand: the
                // request is withdrawn. Back to Draft also withdraws a standing approval.
                $reason = $newStage === 'draft'
                    ? "Returned to Draft by {$who}"
                    : 'Moved to ' . self::statusName($conn, $newStatusId) . " by {$who} before a decision";
                changeApprovalClose($conn, (int)$round['id'], 'withdrawn', $reason);
                if ($round['state'] === 'approved') {
                    $conn->prepare("UPDATE changes SET approval_datetime = NULL WHERE id = ?")->execute([$changeId]);
                }
                $after[] = self::roundEvent($conn, 'change.approval_withdrawn', $fresh, (int)$round['id'], $reason);
                $round = null;
            }
        }

        // A material edit while a round stands (§6). Keep (Record's default): nothing is
        // written - the Approval panel compares the round's snapshot with the content and
        // says "approved against an earlier version". Withdraw (and always in Enforce):
        // the round is superseded and the change goes back to the board.
        if ($round && changeApprovalContentHash($current, $cfg['material']) !== changeApprovalContentHash($fresh, $cfg['material'])
            && $cfg['edit_withdraws']) {
            $reason = implode(', ', self::materialChanged($current, $fresh, $cfg)) . " edited by {$who}";
            changeApprovalClose($conn, (int)$round['id'], 'superseded', mb_substr($reason, 0, 255));
            if ($round['state'] === 'approved') {
                $awaiting = changeStatusForStage($conn, 'awaiting');
                if ($awaiting) {
                    $conn->prepare("UPDATE changes SET status_id = ?, approval_datetime = NULL, modified_datetime = UTC_TIMESTAMP() WHERE id = ?")
                         ->execute([$awaiting['id'], $changeId]);
                    self::auditWrite($conn, $changeId, $actorId, 'status_change', 'Status',
                        self::statusName($conn, (int)$fresh['status_id']), $awaiting['name']);
                }
                $after[] = self::roundEvent($conn, 'change.approval_withdrawn', $fresh, (int)$round['id'], $reason);
            }
            self::clearCabVotes($conn, $changeId, $actorId);
            $fresh = self::rawRow($conn, $changeId);
            $roundId = changeApprovalOpenRound($conn, $fresh, self::routeFor($conn, $fresh), $actorId ?: null, $cfg);
            $after[] = self::roundEvent($conn, 'change.resubmitted', $fresh, $roundId, $reason);
        }

        // change.approved on a genuine manual transition into the approved stage.
        if ($becameApproved && !$preAuthorised) {
            $joined = self::loadJoined($conn, $ctx, $changeId);
            $after[] = fn() => self::approvedDispatch($changeId, $joined['title'], $joined['risk_level'],
                $joined['approver_id'] !== null ? (int)$joined['approver_id'] : null, 'manual');
        }
        return $after;
    }

    /**
     * Cancel a change: move it to the Stopped-stage status Settings names (by default the
     * last one, Cancelled on a seeded install - see changeCancelTarget()) and withdraw any
     * open round, keeping every record. This is what a change that has approval history
     * gets instead of Delete (§4) - an audit months later needs the abandoned changes as
     * much as the finished ones.
     *
     * @param int $changeId  the change
     * @param array $in  reason (optional) - why, in words; it goes on the record
     */
    public static function cancelChange(PDO $conn, ActorContext $ctx, int $changeId, array $in): void
    {
        self::assertCanWrite($conn, $ctx);
        $after = self::inTransaction($conn, function () use ($conn, $ctx, $changeId, $in) {
            self::lockRow($conn, $changeId);
            $row = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
            $target = changeCancelTarget($conn, changeApprovalSettings($conn));
            if (!$target) {
                throw new ServiceError('conflict', 'no_stopped_status', t('change-management.approval.no_stopped_status'));
            }
            if ($row['status_stage'] === 'stopped') {
                return [];   // already stopped - nothing to do
            }
            $reasonText = mb_substr(trim((string)($in['reason'] ?? '')), 0, 200);
            $who = self::actorName($conn, $ctx);
            $conn->prepare("UPDATE changes SET status_id = ?, modified_datetime = UTC_TIMESTAMP() WHERE id = ?")
                 ->execute([$target['id'], $changeId]);
            self::auditWrite($conn, $changeId, $ctx->actorId, 'status_change', 'Status', $row['status_name'],
                $target['name'] . ($reasonText !== '' ? ' - ' . $reasonText : ''));
            $after = [];
            $round = changeApprovalCurrent($conn, $changeId);
            if ($round && $round['state'] === 'open') {
                $reason = "Cancelled by {$who}" . ($reasonText !== '' ? ": {$reasonText}" : '');
                changeApprovalClose($conn, (int)$round['id'], 'withdrawn', mb_substr($reason, 0, 255));
                $after[] = self::roundEvent($conn, 'change.approval_withdrawn', self::rawRow($conn, $changeId), (int)$round['id'], $reason);
            }
            return $after;
        });
        self::afterCommit($after);
    }

    /**
     * The named approver decides a change awaiting their approval (route 'approver').
     * Until #180 the Approver field was a label with no button; now it is a decision,
     * recorded on the round like a CAB vote, and checked against the version on screen.
     * Returns [change_id, decision, status_changed, new_status].
     *
     * @param int $changeId  the change
     * @param array $in  decision ('approve' or 'reject'), note, approval_id, content_hash
     */
    public static function decideApproval(PDO $conn, ActorContext $ctx, int $changeId, array $in): array
    {
        [$result, $after] = self::inTransaction($conn, function () use ($conn, $ctx, $changeId, $in) {
            self::lockRow($conn, $changeId);
            $row = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
            $cfg = changeApprovalSettings($conn);
            $actorId = $ctx->actorId;

            $decision = strtolower((string)($in['decision'] ?? ''));
            if (!in_array($decision, ['approve', 'reject'], true)) {
                throw new ServiceError('validation', 'invalid_field', "'decision' must be approve or reject.");
            }
            $round = changeApprovalCurrent($conn, $changeId);
            if (!self::roundAwaitsDecision($row, $round)) {
                throw new ServiceError('conflict', 'not_awaiting_approval', t('change-management.approval.not_awaiting'));
            }
            // The board decides a CAB change; the named approver decides the rest
            // (including an emergency change with no CAB).
            if (!empty($row['cab_required']) || !in_array($round['route'], ['approver', 'emergency', 'legacy'], true)) {
                throw new ServiceError('conflict', 'not_approver_route', t('change-management.approval.not_approver_route'));
            }
            if ((int)($row['approver_id'] ?? 0) !== $actorId || $actorId <= 0) {
                throw new ServiceError('forbidden', 'forbidden', t('change-management.approval.not_the_approver'));
            }
            changeApprovalCheckVersion($row, $round, $in['approval_id'] ?? null, $in['content_hash'] ?? null, $cfg);
            $independent = changeApprovalIsIndependent($row, $actorId, $cfg);
            self::guardIndependence($row, $actorId, $cfg);

            $note = trim((string)($in['note'] ?? ''));
            $who = self::actorName($conn, $ctx);
            $approve = $decision === 'approve';
            $target = $approve ? changeStatusForStage($conn, 'approved') : self::rejectTarget($conn, $cfg);
            changeApprovalClose($conn, (int)$round['id'], $approve ? 'approved' : 'rejected', null, $actorId, $note !== '' ? $note : null, $independent);
            if ($approve) {
                // The approved round stays the change's current one.
                $conn->prepare("UPDATE changes SET approval_id = ? WHERE id = ?")->execute([(int)$round['id'], $changeId]);
            }
            self::auditWrite($conn, $changeId, $actorId, 'cab_vote', 'Approver', null,
                ($approve ? 'Approved' : 'Rejected') . " by {$who}" . ($note !== '' ? ': ' . mb_substr($note, 0, 80) : ''));

            $after = [];
            $newStatus = null;
            if ($target && $row['status_stage'] === 'awaiting') {
                $conn->prepare(
                    "UPDATE changes SET status_id = ?, modified_datetime = UTC_TIMESTAMP()"
                    . ($approve ? ', approval_datetime = UTC_TIMESTAMP()' : '') . ' WHERE id = ?'
                )->execute([$target['id'], $changeId]);
                self::auditWrite($conn, $changeId, $actorId, 'status_change', 'Status', $row['status_name'], $target['name']);
                $newStatus = $target['name'];
            } elseif ($approve) {
                $conn->prepare("UPDATE changes SET approval_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
            }
            $fresh = self::rawRow($conn, $changeId);
            if ($approve) {
                $after[] = fn() => self::approvedDispatch($changeId, $row['title'], $row['risk_level'], $actorId, 'approver');
            } else {
                $after[] = self::roundEvent($conn, 'change.rejected', $fresh, (int)$round['id'], $note, $actorId);
            }
            return [[
                'change_id'      => $changeId,
                'decision'       => $decision,
                'status_changed' => $newStatus !== null,
                'new_status'     => $newStatus,
            ], $after];
        });
        self::afterCommit($after);
        return $result;
    }

    /**
     * Delete a change permanently: attachment files + rows, cascade children.
     *
     * @param int $changeId  the change to delete, with its attachments
     */
    public static function deleteChange(PDO $conn, ActorContext $ctx, int $changeId): void
    {
        self::assertCanWrite($conn, $ctx);
        // The rows go inside the transaction; the files only once it has committed, so
        // a failed delete never leaves a change whose attachments have vanished.
        [$files, $title] = self::inTransaction($conn, function () use ($conn, $ctx, $changeId) {
            self::lockRow($conn, $changeId);
            $row = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
            // A change that has ever been submitted is evidence (§4). Where the settings
            // say so - and always in Enforce mode - it can be cancelled, not deleted.
            if (changeApprovalHasHistory($conn, $changeId)) {
                if (changeApprovalSettings($conn)['delete_refused']) {
                    throw new ServiceError('conflict', 'change_has_approval_history', t('change-management.approval.delete_refused'));
                }
                // TRAP: change_approvals is ON DELETE RESTRICT, so the rounds go first,
                // deliberately and here, or the DELETE below fails. Votes cascade.
                $conn->prepare("UPDATE changes SET approval_id = NULL WHERE id = ?")->execute([$changeId]);
                $conn->prepare("DELETE FROM change_approvals WHERE change_id = ?")->execute([$changeId]);
            }
            $att = $conn->prepare("SELECT file_path FROM change_attachments WHERE change_id = ?");
            $att->execute([$changeId]);
            $files = $att->fetchAll(PDO::FETCH_COLUMN);
            $conn->prepare("DELETE FROM change_attachments WHERE change_id = ?")->execute([$changeId]);
            if (self::ciLinksReady($conn)) $conn->prepare("DELETE FROM change_cmdb_objects WHERE change_id = ?")->execute([$changeId]);   // GH #509
            $conn->prepare("DELETE FROM changes WHERE id = ?")->execute([$changeId]);
            return [$files, $row['title'] ?? null];
        });

        foreach ($files as $path) {
            $filePath = dirname(__DIR__, 2) . '/change-management/attachments/' . $path;
            if (file_exists($filePath)) {
                @unlink($filePath);
            }
        }
        $dir = dirname(__DIR__, 2) . '/change-management/attachments/' . $changeId;
        if (is_dir($dir)) {
            @rmdir($dir);
        }
        searchUnindexRecordSafe($conn, SEARCH_SOURCE_CHANGE, $changeId);
        WorkflowEngine::dispatch('change.deleted', ['change' => ['id' => $changeId, 'title' => $title]]);
    }

    /**
     * An administrator approves a change awaiting approval without the vote, with a
     * written reason (Settings → Approvals → Administrator override). Off by default;
     * never silent: the round says 'override', who, why, and whether it was independent.
     *
     * @param int $changeId  the change
     * @param array $in  reason (required)
     */
    public static function overrideApproval(PDO $conn, ActorContext $ctx, int $changeId, array $in): void
    {
        self::assertCanWrite($conn, $ctx);
        $after = self::inTransaction($conn, function () use ($conn, $ctx, $changeId, $in) {
            self::lockRow($conn, $changeId);
            $row = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
            $cfg = changeApprovalSettings($conn);
            if (!$cfg['override']) {
                throw new ServiceError('forbidden', 'override_off', t('change-management.approval.override_off'));
            }
            $adm = $conn->prepare("SELECT is_admin FROM analysts WHERE id = ? AND is_active = 1");
            $adm->execute([$ctx->actorId]);
            if ((int)$adm->fetchColumn() !== 1) {
                throw new ServiceError('forbidden', 'forbidden', t('change-management.approval.override_admin_only'));
            }
            $reason = trim((string)($in['reason'] ?? ''));
            if ($reason === '') {
                throw new ServiceError('validation', 'missing_field', t('change-management.approval.override_reason_required'));
            }
            $round = changeApprovalCurrent($conn, $changeId);
            if (!self::roundAwaitsDecision($row, $round)) {
                throw new ServiceError('conflict', 'not_awaiting_approval', t('change-management.approval.not_awaiting'));
            }
            $who = self::actorName($conn, $ctx);
            changeApprovalClose($conn, (int)$round['id'], 'withdrawn', mb_substr("Approved by override by {$who}", 0, 255));
            $fresh = self::rawRow($conn, $changeId);
            changeApprovalRecordApproved($conn, $fresh, 'override', $ctx->actorId, mb_substr($reason, 0, 2000), $cfg);
            self::auditWrite($conn, $changeId, $ctx->actorId, 'cab_vote', 'Override', null,
                "Approved by override by {$who}: " . mb_substr($reason, 0, 80));
            if ($row['status_stage'] === 'awaiting') {
                $target = changeStatusForStage($conn, 'approved');
                if ($target) {
                    $conn->prepare("UPDATE changes SET status_id = ?, approval_datetime = UTC_TIMESTAMP(), modified_datetime = UTC_TIMESTAMP() WHERE id = ?")
                         ->execute([$target['id'], $changeId]);
                    self::auditWrite($conn, $changeId, $ctx->actorId, 'status_change', 'Status', $row['status_name'], $target['name']);
                }
            } else {
                $conn->prepare("UPDATE changes SET approval_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
            }
            return [fn() => self::approvedDispatch($changeId, $row['title'], $row['risk_level'],
                $row['approver_id'] !== null ? (int)$row['approver_id'] : null, 'override')];
        });
        self::afterCommit($after);
    }

    // ======================================================================
    //  Comments
    // ======================================================================

    /**
     * Append an internal comment to a change. Returns the comment id.
     *
     * @param int $changeId  the change to comment on
     * @param array $in  text (required) - the comment, stored as internal
     */
    public static function createComment(PDO $conn, ActorContext $ctx, int $changeId, array $in): int
    {
        self::assertCanWrite($conn, $ctx);
        self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
        $text = trim((string)($in['text'] ?? ''));
        if ($text === '') {
            throw new ServiceError('validation', 'missing_field', "'text' is required.");
        }
        $actorId = $ctx->actorId;
        $conn->prepare(
            "INSERT INTO change_comments (change_id, analyst_id, comment_text, is_internal, created_datetime)
             VALUES (?, ?, ?, 1, UTC_TIMESTAMP())"
        )->execute([$changeId, $actorId, $text]);
        $commentId = (int)$conn->lastInsertId();

        $preview = mb_strlen($text) > 100 ? mb_substr($text, 0, 100) . '...' : $text;
        self::auditWrite($conn, $changeId, $actorId, 'comment', null, null, $preview);

        return $commentId;
    }

    /**
     * Delete a comment. $changeId scopes the delete (API route); pass null to
     * delete by comment id alone (the UI's delete_comment.php has no change id).
     *
     * @param int $commentId  the change_comments row to delete
     * @param ?int $changeId  the change it must belong to, or null to look it up from the comment
     */
    public static function deleteComment(PDO $conn, ActorContext $ctx, int $commentId, ?int $changeId = null): void
    {
        self::assertCanWrite($conn, $ctx);
        // Resolve the owning change so company scope is enforced even when the
        // caller only has the comment id (the UI's delete_comment.php).
        if ($changeId === null) {
            $lk = $conn->prepare("SELECT change_id FROM change_comments WHERE id = ?");
            $lk->execute([$commentId]);
            $cid = $lk->fetchColumn();
            if ($cid === false) {
                throw new ServiceError('not_found', 'not_found', 'Comment not found.');
            }
            $changeId = (int)$cid;
        }
        self::loadJoined($conn, $ctx, $changeId);   // 404 if the change is gone / out of scope

        // A deleted comment leaves the timeline, not the evidence: its text, author
        // and date are copied into the revisions first, and the deletion is audited.
        self::inTransaction($conn, function () use ($conn, $ctx, $commentId, $changeId) {
            $c = $conn->prepare("SELECT analyst_id, comment_text, created_datetime FROM change_comments WHERE id = ? AND change_id = ? FOR UPDATE");
            $c->execute([$commentId, $changeId]);
            $comment = $c->fetch(PDO::FETCH_ASSOC);
            if (!$comment) {
                throw new ServiceError('not_found', 'not_found', 'Comment not found.');
            }
            $revId = ChangeRevisions::write($conn, $changeId, 'comment', $comment['comment_text'],
                $comment['analyst_id'] !== null ? (int)$comment['analyst_id'] : null, 'deleted', false, $comment['created_datetime']);
            $conn->prepare("DELETE FROM change_comments WHERE id = ? AND change_id = ?")->execute([$commentId, $changeId]);
            $text = (string)$comment['comment_text'];
            $preview = mb_strlen($text) > 100 ? mb_substr($text, 0, 100) . '...' : $text;
            self::auditWrite($conn, $changeId, $ctx->actorId, 'comment_deleted', 'Comment', $preview, 'Revision #' . $revId);
        });
    }

    // ======================================================================
    //  CAB
    // ======================================================================

    /**
     * Replace the CAB roster (diff-sync add/remove/change-required + audit).
     *
     * @param int $changeId  the change whose CAB roster is replaced
     * @param mixed $members  the whole roster, [{analyst_id, is_required?}] - is_required defaults to true; must be an array
     */
    public static function saveCab(PDO $conn, ActorContext $ctx, int $changeId, $members): void
    {
        self::inTransaction($conn, fn() => self::applySaveCab($conn, $ctx, $changeId, $members));
    }

    /**
     * saveCab()'s work, inside its transaction and holding the change's row lock.
     *
     * @param int $changeId  as saveCab()
     * @param mixed $members  as saveCab()
     */
    private static function applySaveCab(PDO $conn, ActorContext $ctx, int $changeId, $members): void
    {
        self::assertCanWrite($conn, $ctx);
        self::lockRow($conn, $changeId);
        $row = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
        $actorId = $ctx->actorId;
        // Enforce mode: the roster is fixed once the change is submitted (F4 - somebody
        // could add themselves as the only required member and approve by vote).
        if (changeApprovalSettings($conn)['enforce'] && $row['status_stage'] !== 'draft' && $row['status_stage'] !== null) {
            throw new ServiceError('conflict', 'approval_locked', t('change-management.approval.locked'));
        }
        if (!analystMayAct($conn, $actorId, Cap::CHANGES_CHOOSE_APPROVERS)) {
            throw new ServiceError('forbidden', 'forbidden', t('change-management.approval.cannot_choose_approvers'));
        }

        if (!is_array($members)) {
            throw new ServiceError('validation', 'missing_field', "'members' is required: [{\"analyst_id\": 1, \"is_required\": true}, …].");
        }
        $wanted = [];
        foreach ($members as $m) {
            $aid = isset($m['analyst_id']) ? (int)$m['analyst_id'] : 0;
            if ($aid <= 0) {
                throw new ServiceError('validation', 'invalid_field', "Each member needs an 'analyst_id'.");
            }
            self::resolveAnalyst($conn, $aid);
            $wanted[$aid] = array_key_exists('is_required', $m) ? (bool)$m['is_required'] : true;
        }

        $exStmt = $conn->prepare("SELECT analyst_id, is_required FROM change_cab_members WHERE change_id = ?");
        $exStmt->execute([$changeId]);
        $existing = [];
        foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(int)$row['analyst_id']] = (bool)$row['is_required'];
        }

        $nameOf = function (int $aid) use ($conn) {
            $s = $conn->prepare("SELECT full_name FROM analysts WHERE id = ?");
            $s->execute([$aid]);
            return $s->fetchColumn() ?: (string)$aid;
        };

        foreach ($wanted as $aid => $isRequired) {
            if (!isset($existing[$aid])) {
                $conn->prepare(
                    "INSERT INTO change_cab_members (change_id, analyst_id, is_required, added_by_id, added_datetime)
                     VALUES (?, ?, ?, ?, UTC_TIMESTAMP())"
                )->execute([$changeId, $aid, $isRequired ? 1 : 0, $actorId]);
                self::auditWrite($conn, $changeId, $actorId, 'cab_vote', 'CAB Member', null,
                    'Added: ' . $nameOf($aid) . ' (' . ($isRequired ? 'Required' : 'Optional') . ')');
            } elseif ($existing[$aid] !== $isRequired) {
                $conn->prepare("UPDATE change_cab_members SET is_required = ? WHERE change_id = ? AND analyst_id = ?")
                     ->execute([$isRequired ? 1 : 0, $changeId, $aid]);
                self::auditWrite($conn, $changeId, $actorId, 'cab_vote', 'CAB Member', null,
                    $nameOf($aid) . ': ' . ($isRequired ? 'Optional → Required' : 'Required → Optional'));
            }
        }
        foreach ($existing as $aid => $isRequired) {
            if (!isset($wanted[$aid])) {
                $conn->prepare("DELETE FROM change_cab_members WHERE change_id = ? AND analyst_id = ?")
                     ->execute([$changeId, $aid]);
                self::auditWrite($conn, $changeId, $actorId, 'cab_vote', 'CAB Member', null, 'Removed: ' . $nameOf($aid));
            }
        }
    }

    /**
     * The acting analyst casts a CAB vote; any required Reject sends the change
     * back to Draft, the all/majority threshold on required members auto-approves.
     * Returns [change_id, vote, status_changed, new_status].
     *
     * @param int $changeId  the change being voted on
     * @param array $in  vote ('Approve', 'Reject' or 'Abstain') and an optional comment
     */
    public static function voteCab(PDO $conn, ActorContext $ctx, int $changeId, array $in): array
    {
        // TRAP: one transaction holding the change's row lock. Two last votes landing
        // together used to both tip the threshold and fire change.approved twice; now
        // the second waits, then sees the change already approved.
        [$result, $after] = self::inTransaction($conn, fn() => self::applyVote($conn, $ctx, $changeId, $in));
        self::afterCommit($after);
        return $result;
    }

    /**
     * voteCab()'s work, inside its transaction. Returns [the result, the events to fire
     * once it has committed].
     *
     * @param int $changeId  as voteCab()
     * @param array $in  as voteCab()
     */
    private static function applyVote(PDO $conn, ActorContext $ctx, int $changeId, array $in): array
    {
        self::lockRow($conn, $changeId);
        $row = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone
        $actorId = $ctx->actorId;
        $cfg = changeApprovalSettings($conn);

        $vote = $in['vote'] ?? '';
        if (!in_array($vote, ['Approve', 'Reject', 'Abstain'], true)) {
            throw new ServiceError('validation', 'invalid_field', "'vote' must be Approve, Reject or Abstain.");
        }
        $voteComment = trim((string)($in['comment'] ?? ''));

        // A vote needs an open round. It used to be accepted on a Draft and counted
        // later, against content that may have changed in between.
        $round = changeApprovalCurrent($conn, $changeId);
        if (!self::roundAwaitsDecision($row, $round)) {
            throw new ServiceError('conflict', 'not_awaiting_approval', t('change-management.approval.not_awaiting'));
        }

        $memberStmt = $conn->prepare("SELECT id, vote, is_required FROM change_cab_members WHERE change_id = ? AND analyst_id = ?");
        $memberStmt->execute([$changeId, $actorId]);
        $membership = $memberStmt->fetch(PDO::FETCH_ASSOC);
        if (!$membership) {
            throw new ServiceError('forbidden', 'forbidden', 'The analyst this key acts as is not a CAB member for this change.');
        }
        if ($membership['vote'] !== null) {
            throw new ServiceError('conflict', 'conflict', 'This CAB member has already voted on this change.');
        }

        // Cast against the version on screen (§5)? Refused where the settings say so;
        // otherwise recorded, with whether it was current.
        $wasCurrent = changeApprovalCheckVersion($row, $round, $in['approval_id'] ?? null, $in['content_hash'] ?? null, $cfg);
        $counted = self::voteCounts($row, $actorId, $cfg);

        $conn->prepare(
            "UPDATE change_cab_members SET vote = ?, vote_comment = ?, vote_datetime = UTC_TIMESTAMP()
             WHERE change_id = ? AND analyst_id = ?"
        )->execute([$vote, $voteComment ?: null, $changeId, $actorId]);
        $conn->prepare(
            "INSERT INTO change_approval_votes (approval_id, analyst_id, is_required, is_counted, vote, comment, content_hash, was_current, voted_datetime)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
        )->execute([(int)$round['id'], $actorId, (int)$membership['is_required'], $counted ? 1 : 0, $vote, $voteComment ?: null,
                    is_string($in['content_hash'] ?? null) && $in['content_hash'] !== '' ? $in['content_hash'] : null,
                    $wasCurrent === null ? null : ($wasCurrent ? 1 : 0)]);

        $analystName = self::actorName($conn, $ctx);
        $auditDisplay = "$vote by $analystName";
        if ($voteComment) {
            $preview = mb_strlen($voteComment) > 80 ? mb_substr($voteComment, 0, 80) . '...' : $voteComment;
            $auditDisplay .= ": $preview";
        }
        if (!$counted) {
            $auditDisplay .= ' (not counted: one of the change\'s own people)';
        }
        if ($wasCurrent === false) {
            $auditDisplay .= ' (cast against an earlier version)';
        }
        self::auditWrite($conn, $changeId, $actorId, 'cab_vote', 'CAB Vote', null, $auditDisplay);

        // Today's arithmetic, over THIS round's counted votes: all = every counted
        // required member approves; majority = more than half of them; one counted
        // required Reject rejects; Abstain never moves anything; optional members never
        // count. In Enforce mode with independence on, the change's own people neither
        // vote nor make up the total.
        $memStmt = $conn->prepare("SELECT analyst_id FROM change_cab_members WHERE change_id = ? AND is_required = 1");
        $memStmt->execute([$changeId]);
        $required = array_values(array_filter(array_map('intval', $memStmt->fetchAll(PDO::FETCH_COLUMN)),
            fn($aid) => self::voteCounts($row, $aid, $cfg)));
        $vStmt = $conn->prepare("SELECT analyst_id, vote FROM change_approval_votes WHERE approval_id = ? AND is_counted = 1 ORDER BY id");
        $vStmt->execute([(int)$round['id']]);
        $votes = [];
        foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $votes[(int)$v['analyst_id']] = $v['vote'];
        }
        $totalRequired = count($required);
        $approved = count(array_filter($required, fn($aid) => ($votes[$aid] ?? null) === 'Approve'));
        $rejected = count(array_filter($required, fn($aid) => ($votes[$aid] ?? null) === 'Reject'));
        $approvalType = $row['cab_approval_type'] ?: 'all';

        // TRAP: the targets come from the STAGE, never a name. Looking up 'Approved' by
        // name set status_id to NULL as soon as somebody renamed it (F3).
        $target = null;
        $isApproval = false;
        if ($rejected > 0) {
            $target = self::rejectTarget($conn, $cfg);
        } elseif ($totalRequired > 0) {
            $thresholdMet = ($approvalType === 'majority') ? ($approved > $totalRequired / 2) : ($approved === $totalRequired);
            if ($thresholdMet) {
                $target = changeStatusForStage($conn, 'approved');
                $isApproval = true;
            }
        }

        $after = [];
        $statusChanged = false;
        $newStatus = null;
        if ($rejected > 0 || $isApproval) {
            // Independent if no counted approval came from the change's own people.
            $own = changeApprovalOwnPeople($row, $cfg);
            $independent = !array_filter($required, fn($aid) => in_array($aid, $own, true) && ($votes[$aid] ?? null) === 'Approve');
            changeApprovalClose($conn, (int)$round['id'], $isApproval ? 'approved' : 'rejected', null, $actorId, null, $independent);
            if ($isApproval) {
                $conn->prepare("UPDATE changes SET approval_id = ? WHERE id = ?")->execute([(int)$round['id'], $changeId]);
            }
            // An emergency change may already be under way or done: its retrospective
            // decision is recorded without moving it back. Only an awaiting change moves.
            if ($target !== null && $row['status_stage'] === 'awaiting') {
                $conn->prepare(
                    "UPDATE changes SET status_id = ?, modified_datetime = UTC_TIMESTAMP()"
                    . ($isApproval ? ', approval_datetime = UTC_TIMESTAMP()' : '') . ' WHERE id = ?'
                )->execute([$target['id'], $changeId]);
                self::auditWrite($conn, $changeId, $actorId, 'status_change', 'Status', $row['status_name'], $target['name']);
                $statusChanged = true;
                $newStatus = $target['name'];
            } elseif ($isApproval) {
                $conn->prepare("UPDATE changes SET approval_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
            }
            if ($isApproval) {
                $after[] = fn() => self::approvedDispatch($changeId, $row['title'] ?? null, $row['risk_level'] ?? null,
                    $row['approver_id'] !== null ? (int)$row['approver_id'] : null, 'cab');
            } else {
                $after[] = self::roundEvent($conn, 'change.rejected', self::rawRow($conn, $changeId), (int)$round['id'], $voteComment, $actorId);
            }
        }

        return [[
            'change_id'      => $changeId,
            'vote'           => $vote,
            'status_changed' => $statusChanged,
            'new_status'     => $newStatus,
            'counted'        => $counted,
            'was_current'    => $wasCurrent,
        ], $after];
    }

    // ======================================================================
    //  Incident (ticket) linking  — twin of ProblemsService::linkTicket
    // ======================================================================

    /**
     * Link a ticket (any type) to a change. Returns [change_id, ticket_id, ticket_number, linked].
     *
     * @param int $changeId  the change to link to
     * @param array $in  ticket_id (required) - the ticket to link
     */
    public static function linkTicket(PDO $conn, ActorContext $ctx, int $changeId, array $in): array
    {
        self::assertCanWrite($conn, $ctx);
        $change = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone / out of scope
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
            $cTid = $change['tenant_id'] === null ? $default : (int)$change['tenant_id'];
            $tTid = $ticket['tenant_id'] === null ? $default : (int)$ticket['tenant_id'];
            if ($cTid !== $tTid) {
                throw new ServiceError('validation', 'invalid_field', 'That ticket belongs to a different company than this change.');
            }
        }

        $dup = $conn->prepare("SELECT id FROM change_tickets WHERE change_id = ? AND ticket_id = ?");
        $dup->execute([$changeId, $ticketId]);
        if ($dup->fetchColumn()) {
            throw new ServiceError('conflict', 'conflict', 'This ticket is already linked to this change.');
        }

        $conn->prepare("INSERT INTO change_tickets (change_id, ticket_id, created_by_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$changeId, $ticketId, $actorId]);
        // TRAP: 'Linked incident' is a stored marker, not wording - the timeline matches it
        // (change-management.js) and shows the translated "linked ticket". Renaming it would
        // orphan every existing history row; the screen went neutral in GH #245, this stays.
        self::auditWrite($conn, $changeId, $actorId, 'field_change', 'Linked incident', null, $ticket['ticket_number']);
        $conn->prepare("UPDATE changes SET modified_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);

        return ['change_id' => $changeId, 'ticket_id' => $ticketId, 'ticket_number' => $ticket['ticket_number'], 'linked' => true];
    }

    /**
     * Unlink a ticket from a change. 404 if not linked. Audited.
     *
     * @param int $changeId  the change to unlink from
     */
    public static function unlinkTicket(PDO $conn, ActorContext $ctx, int $changeId, int $ticketId): void
    {
        self::assertCanWrite($conn, $ctx);
        self::loadJoined($conn, $ctx, $changeId);   // 404 if gone / out of scope
        // Ticket number for the audit trail (before the link is removed).
        $tn = $conn->prepare("SELECT ticket_number FROM tickets WHERE id = ?");
        $tn->execute([$ticketId]);
        $ticketNumber = $tn->fetchColumn() ?: ('#' . $ticketId);

        $stmt = $conn->prepare("DELETE FROM change_tickets WHERE change_id = ? AND ticket_id = ?");
        $stmt->execute([$changeId, $ticketId]);
        if ($stmt->rowCount() === 0) {
            throw new ServiceError('not_found', 'not_found', 'Link not found.');
        }
        self::auditWrite($conn, $changeId, $ctx->actorId, 'field_change', 'Linked incident', $ticketNumber, null);
        $conn->prepare("UPDATE changes SET modified_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
    }

    // ======================================================================
    //  Configuration items a change touches (GH #509)
    // ======================================================================

    /** Has Database Verification made change_cmdb_objects yet? Cached per connection. */
    public static function ciLinksReady(PDO $conn): bool
    {
        static $ready = [];
        $k = spl_object_id($conn);
        if (!isset($ready[$k])) {
            try { $conn->query("SELECT 1 FROM change_cmdb_objects LIMIT 0"); $ready[$k] = true; }
            catch (Throwable $e) { $ready[$k] = false; }
        }
        return $ready[$k];
    }

    /**
     * Link a CI to a change - the way tickets name their Affected CMDB Objects. The
     * actor must see both, and they must belong to one company. Recorded in the change's
     * history; on the CI's side the link shows in its Changes list.
     *
     * @param array $in  cmdb_object_id (required)
     */
    public static function linkCi(PDO $conn, ActorContext $ctx, int $changeId, array $in): array
    {
        self::assertCanWrite($conn, $ctx);
        if (!self::ciLinksReady($conn)) {
            throw new ServiceError('validation', 'invalid_field', 'Run System -> Database Verification before linking configuration items.');
        }
        $change = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone / out of scope
        $ciId = isset($in['cmdb_object_id']) ? (int)$in['cmdb_object_id'] : 0;
        if ($ciId <= 0) {
            throw new ServiceError('validation', 'missing_field', "'cmdb_object_id' is required.");
        }
        if (!self::canAccessTenantRow($conn, $ctx, 'cmdb_objects', $ciId)) {
            throw new ServiceError('not_found', 'not_found', 'Configuration item not found.');
        }
        $ci = $conn->prepare("SELECT name, tenant_id FROM cmdb_objects WHERE id = ?");
        $ci->execute([$ciId]);
        $ci = $ci->fetch(PDO::FETCH_ASSOC);
        if (!$ci) {
            throw new ServiceError('not_found', 'not_found', 'Configuration item not found.');
        }
        // Same-company rule, as for ticket links: NULL normalises to Default.
        if (isMultiTenant($conn)) {
            $default = getDefaultTenantId($conn);
            $cTid = $change['tenant_id'] === null ? $default : (int)$change['tenant_id'];
            $oTid = $ci['tenant_id'] === null ? $default : (int)$ci['tenant_id'];
            if ($cTid !== $oTid) {
                throw new ServiceError('validation', 'invalid_field', 'That configuration item belongs to a different company than this change.');
            }
        }
        try {
            $conn->prepare("INSERT INTO change_cmdb_objects (change_id, cmdb_object_id, created_by_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
                 ->execute([$changeId, $ciId, $ctx->actorId > 0 ? $ctx->actorId : null]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) == 1062) {
                throw new ServiceError('conflict', 'conflict', 'This configuration item is already linked to this change.');
            }
            throw $e;
        }
        self::auditWrite($conn, $changeId, $ctx->actorId, 'field_change', 'Configuration item', null, (string)$ci['name']);
        $conn->prepare("UPDATE changes SET modified_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
        return ['change_id' => $changeId, 'cmdb_object_id' => $ciId, 'linked' => true];
    }

    /** Unlink a CI from a change. 404 if not linked. Audited. */
    public static function unlinkCi(PDO $conn, ActorContext $ctx, int $changeId, int $ciId): void
    {
        self::assertCanWrite($conn, $ctx);
        self::loadJoined($conn, $ctx, $changeId);
        $n = $conn->prepare("SELECT name FROM cmdb_objects WHERE id = ?");
        $n->execute([$ciId]);
        $name = $n->fetchColumn() ?: ('#' . $ciId);
        $st = $conn->prepare("DELETE FROM change_cmdb_objects WHERE change_id = ? AND cmdb_object_id = ?");
        $st->execute([$changeId, $ciId]);
        if ($st->rowCount() === 0) {
            throw new ServiceError('not_found', 'not_found', 'Link not found.');
        }
        self::auditWrite($conn, $changeId, $ctx->actorId, 'field_change', 'Configuration item', (string)$name, null);
        $conn->prepare("UPDATE changes SET modified_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
    }

    /**
     * A change's CIs, what else they could affect, and other changes working on them at
     * the same time - the Configuration items section of a change.
     *
     *   cis       the linked CIs (id, name, class, retired)
     *   affected  what they could affect TOGETHER (cmdbBlastRadiusMany(), GH #523) - one
     *             combined walk, not the union of each CI's own blast radius, so a change
     *             that works on both UPSs feeding a server shows that server affected -
     *             minus the linked CIs themselves, each with its class and grade; shown
     *             only, it sets no impact
     *   overlaps  other changes that name any of the same CIs and whose work window
     *             (work_start_datetime .. work_end_datetime) overlaps this one's; a
     *             warning, never a block. Changes in a closed status are left out.
     *
     * The caller has already checked the actor may see the change; every CI listed is in
     * the change's company (the link rule), and the blast radius is walked within it.
     */
    public static function ciPicture(PDO $conn, ActorContext $ctx, int $changeId): array
    {
        $change = self::loadJoined($conn, $ctx, $changeId);
        if (!self::ciLinksReady($conn)) return ['ready' => false, 'cis' => [], 'affected' => [], 'overlaps' => []];
        require_once __DIR__ . '/../cmdb_impact.php';
        require_once __DIR__ . '/../cmdb_retired.php';
        $retCol = cmdbRetiredReady($conn) ? 'o.retired_datetime' : 'NULL';
        $st = $conn->prepare("SELECT o.id, o.name, c.name AS class_name, $retCol AS retired_datetime
                                FROM change_cmdb_objects l JOIN cmdb_objects o ON o.id = l.cmdb_object_id JOIN cmdb_classes c ON c.id = o.class_id
                               WHERE l.change_id = ? ORDER BY o.name");
        $st->execute([$changeId]);
        $cis = $st->fetchAll(PDO::FETCH_ASSOC);
        $linked = array_map(fn($r) => (int)$r['id'], $cis);
        $affected = [];
        // Grouped by company first: the link rule keeps a change's CIs in its company, but the
        // walk must never cross one even if an older link does (each group walks on its own).
        $byScope = [];
        foreach ($linked as $id) { $byScope[(string)cmdbImpactTenantScope($conn, $id)][] = $id; }
        foreach ($byScope as $scopeKey => $ids) {
            $blast = cmdbBlastRadiusMany($conn, $ids, $scopeKey === '' ? null : (int)$scopeKey);
            foreach ($blast['nodes'] as $n) {
                $nid = (int)$n['id'];
                if (in_array($nid, $linked, true) || isset($affected[$nid])) continue;
                $affected[$nid] = ['id' => $nid, 'name' => $n['name'], 'class_name' => $n['class_name'] ?? null,
                                   'grade' => $blast['grades_used'] ? ($n['grade'] ?? 'affected') : 'affected'];
            }
        }
        $overlaps = [];
        if ($linked && !empty($change['work_start_datetime']) && !empty($change['work_end_datetime'])) {
            $ph = implode(',', array_fill(0, count($linked), '?'));
            $ov = $conn->prepare(
                "SELECT DISTINCT ch.id, ch.title, ch.work_start_datetime, ch.work_end_datetime, ch.tenant_id
                   FROM change_cmdb_objects l
                   JOIN changes ch ON ch.id = l.change_id
                   LEFT JOIN change_statuses cs ON cs.id = ch.status_id
                  WHERE l.cmdb_object_id IN ($ph) AND ch.id <> ?
                    AND COALESCE(cs.is_closed, 0) = 0
                    AND ch.work_start_datetime IS NOT NULL AND ch.work_end_datetime IS NOT NULL
                    AND ch.work_start_datetime < ? AND ch.work_end_datetime > ?
                  ORDER BY ch.work_start_datetime");
            $ov->execute(array_merge($linked, [$changeId, $change['work_end_datetime'], $change['work_start_datetime']]));
            // TRAP: a CI with no company can be linked from changes in several companies -
            // never name another company's change here.
            $scoped = $ctx->companyScope !== null && isMultiTenant($conn);
            $def = $scoped ? getDefaultTenantId($conn) : 0;
            foreach ($ov->fetchAll(PDO::FETCH_ASSOC) as $o) {
                $tid = $o['tenant_id'] === null ? $def : (int)$o['tenant_id'];
                unset($o['tenant_id']);
                if (!$scoped || in_array($tid, $ctx->companyScope, true)) $overlaps[] = $o;
            }
        }
        return ['ready' => true, 'cis' => $cis, 'affected' => array_values($affected), 'overlaps' => $overlaps];
    }

    // ======================================================================
    //  Planned maintenance on Service Status - twin of ProjectToolsService::announce
    // ======================================================================

    /**
     * Announce a change's outage on Service Status as planned maintenance: upcoming
     * until its start, then an incident on the chosen services until its end (see
     * includes/service_status_planned.php). Needs write access to Changes and Service
     * Status. Service Status is install-wide, as for projects: no company check on the
     * services. Returns the planned maintenance id.
     *
     * @param array $in  title, comment, start and end (as statusPlannedUtc() reads them), services - a list of {service_id, impact_level_id}
     */
    public static function announce(PDO $conn, ActorContext $ctx, int $changeId, array $in): int
    {
        self::assertCanWrite($conn, $ctx);
        self::loadJoined($conn, $ctx, $changeId);   // 404 if gone / out of scope
        self::assertServiceStatus($conn, $ctx);
        require_once __DIR__ . '/../service_status_planned.php';
        if (empty($in['start'])) throw new ServiceError('validation', 'missing_field', 'Say when it starts.');
        $id = statusPlannedSave($conn, $ctx, [
            'title'     => $in['title'] ?? '',
            'comment'   => $in['comment'] ?? null,
            'start'     => $in['start'],
            'end'       => $in['end'] ?? null,
            'services'  => is_array($in['services'] ?? null) ? $in['services'] : [],
            'change_id' => $changeId,
        ]);
        self::auditWrite($conn, $changeId, $ctx->actorId, 'announcement', 'Service Status', null, trim((string)($in['title'] ?? '')));
        $conn->prepare("UPDATE changes SET modified_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
        return $id;
    }

    /**
     * Withdraw an announcement that has not started. It must belong to this change.
     *
     * @param int $plannedId  the planned maintenance (status_planned.id) to withdraw
     */
    public static function withdrawAnnouncement(PDO $conn, ActorContext $ctx, int $changeId, int $plannedId): void
    {
        self::assertCanWrite($conn, $ctx);
        self::loadJoined($conn, $ctx, $changeId);
        self::assertServiceStatus($conn, $ctx);
        require_once __DIR__ . '/../service_status_planned.php';
        $row = statusPlannedLoad($conn, $plannedId);
        if ((int)($row['change_id'] ?? 0) !== $changeId) throw new ServiceError('not_found', 'not_found', 'Planned maintenance not found.');
        statusPlannedCancel($conn, $ctx, $plannedId);
        self::auditWrite($conn, $changeId, $ctx->actorId, 'announcement', 'Service Status', $row['title'], null);
        $conn->prepare("UPDATE changes SET modified_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$changeId]);
    }

    /**
     * What a change's Service Status section needs: its announcements, and the services
     * and impact levels for the dialog. null when the analyst cannot open Service Status,
     * or Database Verification has not added the column yet - then there is no section.
     */
    public static function announcements(PDO $conn, int $analystId, int $changeId): ?array
    {
        if ($analystId <= 0 || !analystCanAccessModule($conn, $analystId, 'service-status')) return null;
        require_once __DIR__ . '/../service_status_planned.php';
        if (!statusPlannedReady($conn) || !statusPlannedChangeReady($conn)) return null;
        statusPlannedDue($conn);
        return ['list' => statusPlannedList($conn, ['change_id' => $changeId, 'states' => STATUS_PLANNED_STATES, 'limit' => 50])]
            + statusPlannedChoices($conn);
    }

    /** Announcing needs Service Status as well as Changes. */
    private static function assertServiceStatus(PDO $conn, ActorContext $ctx): void
    {
        if ($ctx->actorId > 0 && !analystCanAccessModule($conn, $ctx->actorId, 'service-status')) {
            throw new ServiceError('forbidden', 'forbidden', 'You need Service Status to announce maintenance.');
        }
    }

    // ======================================================================
    //  Company
    // ======================================================================

    /**
     * Move a change to another company (GH #390), with the tasks linked to it, in
     * one transaction. Shared by the right-click "Move to company" item
     * (api/change-management/move_to_company.php) and
     * POST /api/v1/changes/{id}/move-to-company.
     *
     * Modelled on TasksService::moveTaskToCompany() and the project move (#370):
     * the same two access checks on the target, and the same rule - REFUSE, saying
     * what is in the way, rather than quietly fix. Nothing moves when it refuses.
     *
     * LINKED TICKETS stay where they are and must already be in the target
     * company: linkTicket() refuses a ticket from another company, and a ticket
     * belongs to its requester and may be linked to other changes too. Deleted
     * tickets do not count - nobody can see or unlink them.
     *
     * LINKED TASKS move with the change, with their subtasks. A task's change
     * decides its company (moveTaskToCompany() refuses to leave a task in a
     * different company from its change), so leaving them behind would strand
     * them: they could no longer be moved on their own either. Refused when one
     * of them cannot follow:
     *  - it is part of a project in another company (a project's tasks are in its company);
     *  - it is also linked to a ticket, contract or ANOTHER change in another
     *    company (a subtask can carry its own change link);
     *  - it is a subtask whose parent is not moving and is in another company
     *    (a subtask is always in its parent's company);
     *  - it is in a company the actor cannot reach (not named: that would say it exists).
     * Moving tasks is a Tasks write too, so it needs write access to Tasks as
     * well as Changes; a change with no linked tasks does not ask for it.
     *
     * History: the change gets the same "Company" row the app wrote before; every
     * task that moves gets a "Company" row in its own history.
     *
     * @param int $changeId  the change to move
     * @param int $targetTenantId  the company (tenants.id) to move it to; the actor must reach it
     * @return array{moved:int, from:string, to:string, tasks_moved:int, task_ids:int[]}
     *         moved is 0 when the change is already in that company
     */
    public static function moveToCompany(PDO $conn, ActorContext $ctx, int $changeId, int $targetTenantId): array
    {
        self::assertCanWrite($conn, $ctx);
        $change = self::loadJoined($conn, $ctx, $changeId);   // 404 if gone / out of scope
        if (!isMultiTenant($conn)) {
            throw new ServiceError('validation', 'invalid_field',
                'This install has only one company, so there is nowhere to move a change to.');
        }
        // The caller's scope AND the person behind it - see moveTaskToCompany() for
        // why both. Never analyst 0: "no analyst" is not "every company". One message
        // for "no access" and "no such company", so probing ids cannot reveal which
        // companies exist.
        $noAccess = new ServiceError('validation', 'invalid_field', 'You do not have access to that company.');
        if ($ctx->actorId < 1
                || ($ctx->companyScope !== null && !in_array($targetTenantId, $ctx->companyScope, true))
                || !analystCanAccessTenant($conn, $ctx->actorId, $targetTenantId)) {
            throw $noAccess;
        }
        $target = getTenantById($conn, $targetTenantId);
        if (!$target) throw $noAccess;

        // NULL means the Default company - resolved before comparing, so moving a
        // Default change into Default is not mistaken for a move.
        $default   = (int)getDefaultTenantId($conn);
        $norm      = fn($t) => $t === null ? $default : (int)$t;
        $oldTenant = $norm($change['tenant_id']);
        if ($oldTenant === $targetTenantId) {
            return ['moved' => 0, 'from' => $target['name'], 'to' => $target['name'], 'tasks_moved' => 0, 'task_ids' => []];
        }
        $oldName = getTenantById($conn, $oldTenant)['name'] ?? 'Unknown';
        $source  = $ctx->source === 'api' ? 'api' : 'app';

        $moved = self::inTransaction($conn, function () use ($conn, $ctx, $changeId, $change, $targetTenantId, $target, $oldName, $norm, $source) {
            // Lock first, then read what we act on: the FIRST statement is a locking
            // read, so later reads see rows committed before the lock, not a snapshot
            // taken earlier. A change moved meanwhile by someone else is a conflict.
            $lk = $conn->prepare("SELECT tenant_id FROM changes WHERE id = ? FOR UPDATE");
            $lk->execute([$changeId]);
            $now = $lk->fetch(PDO::FETCH_ASSOC);
            if (!$now || $norm($now['tenant_id']) !== $norm($change['tenant_id'])) {
                throw new ServiceError('conflict', 'conflict', 'This change changed while it was being moved. Try again.');
            }

            // --- linked tickets: must already be in the target -----------------
            $t = $conn->prepare(
                "SELECT t.ticket_number, t.tenant_id FROM change_tickets ct
                   JOIN tickets t ON t.id = ct.ticket_id AND t.deleted_datetime IS NULL
                  WHERE ct.change_id = ? ORDER BY t.id");
            $t->execute([$changeId]);
            $away = [];
            foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($norm($r['tenant_id']) !== $targetTenantId) $away[] = (string)$r['ticket_number'];
            }
            if ($away) {
                $list = implode(', ', array_slice($away, 0, 5)) . (count($away) > 5 ? ' and ' . (count($away) - 5) . ' more' : '');
                throw new ServiceError('validation', 'invalid_field',
                    "Linked tickets must be in the change's company, and these are not in {$target['name']}: {$list}. "
                    . 'Unlink them from the change first.');
            }

            // --- linked tasks and everything beneath them ----------------------
            // Locking reads, so a task linked or added meanwhile is moved too.
            $st = $conn->prepare("SELECT id FROM tasks WHERE change_id = ? FOR UPDATE");
            $st->execute([$changeId]);
            $linked = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            $ids = []; $frontier = $linked;
            while ($frontier) {                                     // iterative: MySQL 5.7 has no recursive CTE
                $ids = array_merge($ids, $frontier);
                $in  = implode(',', array_fill(0, count($frontier), '?'));
                $ch  = $conn->prepare("SELECT id FROM tasks WHERE parent_task_id IN ($in) FOR UPDATE");
                $ch->execute($frontier);
                $frontier = array_values(array_diff(array_map('intval', $ch->fetchAll(PDO::FETCH_COLUMN)), $ids));
            }
            $tasks = [];
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $q = $conn->prepare("SELECT id, title, tenant_id, parent_task_id, project_id, ticket_id, contract_id, change_id FROM tasks WHERE id IN ($in) ORDER BY id");
                $q->execute($ids);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $tasks[(int)$r['id']] = $r;
            }
            if ($tasks) {
                // A Tasks write as well: read-only (or no) access to Tasks moves no task.
                TasksService::assertCanWrite($conn, $ctx);
                if ($ctx->actorId > 0 && analystModuleLevel($conn, $ctx->actorId, 'tasks') === null) {
                    throw new ServiceError('forbidden', 'forbidden',
                        'The tasks linked to this change would move with it, and you do not have access to Tasks.');
                }
            }
            foreach ($tasks as $r) {
                $title = (string)$r['title'];
                // Outside the actor's companies: refused without its name, which would
                // tell them it exists. Only reachable with data already out of step.
                if ($ctx->companyScope !== null && !in_array($norm($r['tenant_id']), $ctx->companyScope, true)) {
                    throw new ServiceError('validation', 'invalid_field',
                        'A task linked to this change is in a company you do not have access to, so the change cannot be moved.');
                }
                if (!empty($r['parent_task_id']) && !isset($tasks[(int)$r['parent_task_id']])) {
                    $p = $conn->prepare("SELECT title, tenant_id FROM tasks WHERE id = ?");
                    $p->execute([(int)$r['parent_task_id']]);
                    $parent = $p->fetch(PDO::FETCH_ASSOC);
                    if ($parent && $norm($parent['tenant_id']) !== $targetTenantId) {
                        throw new ServiceError('validation', 'invalid_field',
                            "The linked task \"{$title}\" is a subtask of \"{$parent['title']}\", and a subtask is always in its parent's company. "
                            . "Remove the link from \"{$title}\", or move \"{$parent['title']}\" to {$target['name']} first.");
                    }
                }
                if (!empty($r['project_id'])) {
                    $p = $conn->prepare("SELECT name, tenant_id FROM projects WHERE id = ?");
                    $p->execute([(int)$r['project_id']]);
                    $proj = $p->fetch(PDO::FETCH_ASSOC);
                    if ($proj && $norm($proj['tenant_id']) !== $targetTenantId) {
                        throw new ServiceError('validation', 'invalid_field',
                            "The linked task \"{$title}\" is part of the project \"{$proj['name']}\", and a project's tasks are in its company. "
                            . 'Take it out of the project, or remove its link to this change, then move the change.');
                    }
                }
                if (!empty($r['ticket_id'])) {
                    $p = $conn->prepare("SELECT tenant_id FROM tickets WHERE id = ?");
                    $p->execute([(int)$r['ticket_id']]);
                    $tt = $p->fetch(PDO::FETCH_ASSOC);
                    if ($tt && $norm($tt['tenant_id']) !== $targetTenantId) {
                        throw new ServiceError('validation', 'invalid_field',
                            "The linked task \"{$title}\" is also linked to a ticket in another company. Remove one of the links, then move the change.");
                    }
                }
                // A subtask can be linked to a change of its own: that change decides its
                // company too, so it is not dragged away from it.
                if (!empty($r['change_id']) && (int)$r['change_id'] !== $changeId) {
                    $p = $conn->prepare("SELECT tenant_id FROM changes WHERE id = ?");
                    $p->execute([(int)$r['change_id']]);
                    $oc = $p->fetch(PDO::FETCH_ASSOC);
                    if ($oc && $norm($oc['tenant_id']) !== $targetTenantId) {
                        throw new ServiceError('validation', 'invalid_field',
                            "The linked task \"{$title}\" is also linked to another change in another company. Remove one of the links, then move the change.");
                    }
                }
                // Contracts have a company since 3.5.0; before Database Verification
                // they have none, and then cannot stand in the way.
                if (!empty($r['contract_id']) && contractTenantReady($conn)) {
                    $ct = contractTenantOf($conn, (int)$r['contract_id']);
                    if ($ct !== null && $ct !== $targetTenantId) {
                        throw new ServiceError('validation', 'invalid_field',
                            "The linked task \"{$title}\" is also linked to a contract in another company. Remove one of the links, then move the change.");
                    }
                }
            }

            // --- the move ------------------------------------------------------
            $conn->prepare("UPDATE changes SET tenant_id = ?, modified_datetime = UTC_TIMESTAMP() WHERE id = ?")
                 ->execute([$targetTenantId, $changeId]);
            self::auditWrite($conn, $changeId, $ctx->actorId, 'field_change', 'Company', $oldName, $target['name']);

            // Only the tasks not already there; each says in its history why it moved.
            $movedTasks = array_values(array_map('intval', array_keys(array_filter($tasks, fn($r) => $norm($r['tenant_id']) !== $targetTenantId))));
            if ($movedTasks) {
                $in = implode(',', array_fill(0, count($movedTasks), '?'));
                $conn->prepare("UPDATE tasks SET tenant_id = ?, updated_datetime = UTC_TIMESTAMP() WHERE id IN ($in)")
                     ->execute(array_merge([$targetTenantId], $movedTasks));
                $aud = $conn->prepare(
                    "INSERT INTO task_audit (task_id, analyst_id, field_name, old_value, new_value, source, created_datetime)
                     VALUES (?, ?, 'Company', ?, ?, ?, UTC_TIMESTAMP())");
                foreach ($movedTasks as $tid) {
                    $from = getTenantById($conn, $norm($tasks[$tid]['tenant_id']))['name'] ?? 'Unknown';
                    $aud->execute([$tid, $ctx->actorId, $from, $target['name'], $source]);
                }
            }
            return ['moved' => 1, 'from' => $oldName, 'to' => $target['name'], 'tasks_moved' => count($movedTasks), 'task_ids' => $movedTasks];
        });
        searchIndexRecordSafe($conn, SEARCH_SOURCE_CHANGE, $changeId);
        foreach ($moved['task_ids'] as $tid) searchIndexRecordSafe($conn, SEARCH_SOURCE_TASK, (int)$tid);
        return $moved;
    }

    // ======================================================================
    //  Attachments
    // ======================================================================

    /**
     * Store native evidence from either adapter, authorising before disk writes.
     * Reference uniqueness is per change and acting analyst (survives key rotation).
     * Reusing one requires the same filename and bytes. Owns its transaction:
     * a later caller rollback could not undo a file move. Never edits change content.
     * @return array{id:int,replayed:bool}
     */
    public static function uploadAttachment(PDO $conn, ActorContext $ctx, int $changeId, array $file, ?string $reference = null): array
    {
        self::assertCanWrite($conn, $ctx);
        if ($reference !== null && !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $reference)) {
            throw new ServiceError('validation', 'invalid_field', 'client_reference must be 1-128 ASCII letters, digits, dots, underscores, colons or hyphens.');
        }
        if ($conn->inTransaction()) { throw new LogicException('Attachment uploads must own their transaction.'); }
        require_once __DIR__ . '/../uploads.php';
        $stored = null;
        $conn->beginTransaction();
        try {
            self::lockRow($conn, $changeId);
            self::loadJoined($conn, $ctx, $changeId);
            try {
                $stored = uploadStoreFile($file, dirname(__DIR__, 2) . '/change-management/attachments/' . $changeId);
            } catch (Exception $e) {
                throw new ServiceError('validation', 'invalid_file', $e->getMessage());
            }
            $sha256 = hash_file('sha256', $stored['path']);
            if ($sha256 === false) { throw new RuntimeException('Could not hash stored evidence.'); }
            if ($reference !== null) {
                $find = $conn->prepare('SELECT id, file_name, sha256 FROM change_attachments
                    WHERE change_id=? AND uploaded_by_id=? AND client_reference=?');
                $find->execute([$changeId, $ctx->actorId, $reference]);
                if ($existing = $find->fetch(PDO::FETCH_ASSOC)) {
                    if ($existing['file_name'] !== $stored['original_name'] || $existing['sha256'] !== $sha256) {
                        throw new ServiceError('conflict', 'reference_conflict', 'This client_reference already names different evidence.');
                    }
                    unlink($stored['path']); $stored = null;
                    $conn->commit();
                    return ['id'=>(int)$existing['id'], 'replayed'=>true];
                }
            }
            $conn->prepare('INSERT INTO change_attachments
                (change_id,file_name,file_path,file_size,file_type,uploaded_by_id,uploaded_datetime,sha256,client_reference)
                VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(),?,?)')->execute([
                $changeId,$stored['original_name'],$changeId . '/' . $stored['stored_name'],$stored['size'],
                $stored['mime'],$ctx->actorId,$sha256,$reference,
            ]);
            $id = (int)$conn->lastInsertId();
            self::auditAttachment($conn, $ctx, $changeId, true, $stored['original_name'], $sha256);
            $conn->commit();
            return ['id'=>$id, 'replayed'=>false];
        } catch (Throwable $e) {
            if ($conn->inTransaction()) { $conn->rollBack(); }
            if ($stored !== null) { @unlink($stored['path']); }
            throw $e;
        }
    }

    /**
     * Record that a file was attached to, or removed from, a change. Attachments are
     * evidence (the help page suggests attaching approval emails), so neither may
     * happen without a trace. The sha256 shows the file is the one that was attached.
     *
     * @param int $changeId  the change
     * @param bool $added  true for an upload, false for a delete
     * @param string $fileName  the name the person recognises
     * @param ?string $sha256  the file's sha256, when known
     */
    public static function auditAttachment(PDO $conn, ActorContext $ctx, int $changeId, bool $added, string $fileName, ?string $sha256): void
    {
        $label = $fileName . ($sha256 ? ' (sha256 ' . substr($sha256, 0, 12) . '…)' : '');
        self::auditWrite($conn, $changeId, $ctx->actorId, 'attachment', 'Attachment',
            $added ? null : $label, $added ? $label : null);
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /**
     * Run $fn inside a transaction - or inside the caller's, when one is already open
     * (analyst offboarding moves many records in one go). Rolls back on ANY throwable,
     * so a failed save leaves neither the change nor its revisions half-written.
     *
     * @param callable $fn  the work; its return value is returned
     */
    private static function inTransaction(PDO $conn, callable $fn)
    {
        if ($conn->inTransaction()) {
            return $fn();
        }
        $conn->beginTransaction();
        try {
            $result = $fn();
            $conn->commit();
            return $result;
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Fire the events a write collected, once it has committed. TRAP: never inside the
     * transaction - a rolled-back change must not have sent its email.
     *
     * @param callable[] $after  closures returned by an apply*() method
     */
    private static function afterCommit(array $after): void
    {
        foreach ($after as $fn) {
            $fn();
        }
    }

    /**
     * The changes row as stored (no joins), for the approval rules.
     *
     * @param int $changeId  the change
     */
    private static function rawRow(PDO $conn, int $changeId): array
    {
        $s = $conn->prepare("SELECT * FROM changes WHERE id = ?");
        $s->execute([$changeId]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Read only access (#180 Part 3), in the service as well as the endpoints - so an API
     * key acting as an analyst who was given Read only cannot PATCH a change either, even
     * if the key holds changes.update. Only an explicit Read only refuses: an analyst
     * with no module access at all is not refused here, because the REST API has never
     * consulted it (F7) and starting to would be a separate decision.
     *
     * TRAP: not called by voteCab() or decideApproval(). Approving is identity, not a
     * write - a read-only approver must still be able to approve.
     */
    private static function assertCanWrite(PDO $conn, ActorContext $ctx): void
    {
        if ($ctx->actorId > 0 && analystModuleLevel($conn, $ctx->actorId, 'changes') === 'read') {
            throw new ServiceError('forbidden', 'read_only', 'You have read-only access to Change Management.');
        }
    }

    /**
     * Pre-authorise a standard change if its template allows it now (§8): record an approved
     * 'pre_authorised' round naming the template version and who approved it, stamp the
     * approval, and move a change entering awaiting on to the first approved status. Returns
     * the events to fire, or null when the template does not pre-authorise it - the change
     * then takes the normal route, and the page says why.
     *
     * @param int $changeId  the change, already saved
     * @param string $stage  the stage it is entering
     * @param int $actorId  who is submitting it (must be allowed to use the template)
     * @param array $cfg  changeApprovalSettings()
     */
    private static function preAuthorise(PDO $conn, int $changeId, string $stage, int $actorId, array $cfg): ?array
    {
        $row = self::rawRow($conn, $changeId);
        $chk = ChangeTemplates::check($conn, $row, $cfg, $actorId);
        if (!$chk['ok']) {
            return null;
        }
        $current = changeApprovalCurrent($conn, $changeId);
        if ($current) {
            changeApprovalClose($conn, (int)$current['id'], $current['state'] === 'open' ? 'withdrawn' : 'superseded', 'Pre-authorised by its template');
        }
        changeApprovalRecordApproved($conn, $row, 'pre_authorised', null, ChangeTemplates::decisionNote($chk['version']), $cfg);
        $conn->prepare("UPDATE changes SET approval_datetime = COALESCE(approval_datetime, UTC_TIMESTAMP()) WHERE id = ?")->execute([$changeId]);
        if ($stage === 'awaiting') {
            $target = changeStatusForStage($conn, 'approved');
            if ($target) {
                $from = self::statusName($conn, (int)$row['status_id']);
                $conn->prepare("UPDATE changes SET status_id = ?, modified_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$target['id'], $changeId]);
                self::auditWrite($conn, $changeId, $actorId, 'status_change', 'Status', $from, $target['name']);
            }
        }
        self::auditWrite($conn, $changeId, $actorId, 'cab_vote', 'Template', null, ChangeTemplates::decisionNote($chk['version']));
        return [fn() => self::approvedDispatch($changeId, $row['title'] ?? null, $row['risk_level'] ?? null, null, 'pre_authorised')];
    }

    /**
     * The route a new round takes: 'emergency' for a type approved afterwards, otherwise
     * the board (cab), the named approver, or nobody yet (manual).
     *
     * @param array $row  the changes row
     */
    private static function routeFor(PDO $conn, array $row): string
    {
        return changeTypeIsEmergency($conn, $row) ? 'emergency' : changeApprovalRoute($row);
    }

    /**
     * Is a decision possible now? An open round, on a change awaiting approval - or an
     * emergency change, which may already be under way while its decision is pending.
     *
     * @param array $row  the joined change row
     * @param ?array $round  the current round
     */
    private static function roundAwaitsDecision(array $row, ?array $round): bool
    {
        return $round && $round['state'] === 'open'
            && ($row['status_stage'] === 'awaiting' || $round['route'] === 'emergency');
    }

    /**
     * The required CAB members of a change.
     *
     * @param int $changeId  the change
     * @return int[]
     */
    private static function requiredCabIds(PDO $conn, int $changeId): array
    {
        $s = $conn->prepare("SELECT analyst_id FROM change_cab_members WHERE change_id = ? AND is_required = 1");
        $s->execute([$changeId]);
        return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The acting analyst's display name, for the reasons written on a round.
     */
    private static function actorName(PDO $conn, ActorContext $ctx): string
    {
        if ($ctx->actorId > 0) {
            $s = $conn->prepare("SELECT full_name FROM analysts WHERE id = ?");
            $s->execute([$ctx->actorId]);
            $name = $s->fetchColumn();
            if ($name) return (string)$name;
        }
        return $ctx->actorName !== '' ? $ctx->actorName : 'System';
    }

    /**
     * A status's name by id.
     *
     * @param int $statusId  a change_statuses id
     */
    private static function statusName(PDO $conn, int $statusId): string
    {
        $s = $conn->prepare("SELECT name FROM change_statuses WHERE id = ?");
        $s->execute([$statusId]);
        return (string)($s->fetchColumn() ?: '');
    }

    /**
     * Clear the CAB members' votes for a new round (the member rows hold the current
     * round's vote only; the history is change_approval_votes).
     *
     * @param int $changeId  the change
     * @param int $actorId  who caused it, for the audit row
     */
    private static function clearCabVotes(PDO $conn, int $changeId, int $actorId): void
    {
        $clr = $conn->prepare(
            "UPDATE change_cab_members SET vote = NULL, vote_comment = NULL, vote_datetime = NULL
              WHERE change_id = ? AND vote IS NOT NULL"
        );
        $clr->execute([$changeId]);
        if ($clr->rowCount() > 0) {
            self::auditWrite($conn, $changeId, $actorId, 'cab_vote', 'CAB Vote', null,
                'Votes from the previous submission cleared (' . $clr->rowCount() . ')');
        }
    }

    /**
     * Where a rejection sends a change: the status chosen in Settings → Approvals, if it
     * is still active and in the Draft or Stopped stage, else the first Draft-stage one.
     *
     * @param array $cfg  changeApprovalSettings()
     */
    private static function rejectTarget(PDO $conn, array $cfg): ?array
    {
        if ($cfg['reject_status_id']) {
            $s = $conn->prepare("SELECT id, name FROM change_statuses WHERE id = ? AND is_active = 1 AND stage IN ('draft', 'stopped')");
            $s->execute([$cfg['reject_status_id']]);
            $r = $s->fetch(PDO::FETCH_ASSOC);
            if ($r) return ['id' => (int)$r['id'], 'name' => $r['name']];
        }
        return changeStatusForStage($conn, 'draft');
    }

    /**
     * Does this analyst's vote count? Always in Record mode (the round is marked not
     * independent instead); in Enforce mode the change's own people are recorded but
     * not counted, unless Settings allows approving your own change.
     *
     * @param array $row  the changes row
     * @param int $analystId  the voter
     * @param array $cfg  changeApprovalSettings()
     */
    private static function voteCounts(array $row, int $analystId, array $cfg): bool
    {
        return !$cfg['enforce'] || $cfg['own_allowed'] || changeApprovalIsIndependent($row, $analystId, $cfg);
    }

    /**
     * Refuse a decision by one of the change's own people where independence is
     * enforced (Enforce mode, "Approving your own change: Not allowed").
     *
     * @param array $row  the changes row
     * @param int $analystId  who is deciding
     * @param array $cfg  changeApprovalSettings()
     */
    private static function guardIndependence(array $row, int $analystId, array $cfg): void
    {
        if ($cfg['enforce'] && !$cfg['own_allowed'] && !changeApprovalIsIndependent($row, $analystId, $cfg)) {
            throw new ServiceError('forbidden', 'not_independent', t('change-management.approval.not_independent'));
        }
    }

    /**
     * The labels of the material fields that differ between two versions of a change,
     * for the reason written on a superseded round ("Test plan, Rollback plan edited by Sam").
     *
     * @param array $before  the row before the save
     * @param array $after  the row after it
     * @param array $cfg  changeApprovalSettings()
     */
    private static function materialChanged(array $before, array $after, array $cfg): array
    {
        $labels = [
            'title' => 'Title', 'description' => 'Description', 'reason_for_change' => 'Reason for change',
            'risk_evaluation' => 'Risk evaluation', 'risk_likelihood' => 'Risk likelihood', 'risk_impact_score' => 'Risk impact',
            'test_plan' => 'Test plan', 'rollback_plan' => 'Rollback plan', 'change_type_id' => 'Type', 'impact_id' => 'Impact',
            'priority_id' => 'Priority', 'assigned_to_id' => 'Assigned to', 'work_window' => 'Work window', 'outage_window' => 'Outage window',
        ];
        $a = changeApprovalMaterialValues($before, $cfg['material']);
        $b = changeApprovalMaterialValues($after, $cfg['material']);
        $out = [];
        foreach ($b as $k => $v) {
            if (($a[$k] ?? null) !== $v) $out[] = $labels[$k] ?? $k;
        }
        return $out ?: ['Content'];
    }

    /**
     * A round event for the workflow engine, as a closure to fire after the commit.
     * notify_ids is who should look: the required CAB members, or the named approver.
     *
     * @param string $event  change.submitted | change.resubmitted | change.rejected | change.approval_withdrawn
     * @param array $row  the changes row
     * @param int $roundId  the round
     * @param ?string $reason  why, in words
     * @param ?int $decidedBy  who decided (change.rejected)
     */
    private static function roundEvent(PDO $conn, string $event, array $row, int $roundId, ?string $reason = null, ?int $decidedBy = null): callable
    {
        $r = $conn->prepare("SELECT round_no, route FROM change_approvals WHERE id = ?");
        $r->execute([$roundId]);
        $round = $r->fetch(PDO::FETCH_ASSOC) ?: ['round_no' => null, 'route' => null];
        $m = $conn->prepare("SELECT analyst_id FROM change_cab_members WHERE change_id = ? AND is_required = 1");
        $m->execute([(int)$row['id']]);
        $notify = !empty($row['cab_required']) ? array_map('intval', $m->fetchAll(PDO::FETCH_COLUMN))
                                                 : (!empty($row['approver_id']) ? [(int)$row['approver_id']] : []);
        $payload = [
            'change'     => ['id' => (int)$row['id'], 'title' => $row['title'] ?? null, 'risk' => $row['risk_level'] ?? null],
            'round'      => ['id' => $roundId, 'no' => $round['round_no'] !== null ? (int)$round['round_no'] : null, 'route' => $round['route']],
            'reason'     => $reason,
            'notify_ids' => $notify,
        ];
        if ($decidedBy !== null) {
            $payload['decided_by'] = ['id' => $decidedBy];
        }
        return function () use ($event, $payload) {
            try {
                WorkflowEngine::dispatch($event, $payload);
            } catch (Exception $wfEx) {
                error_log('Workflow dispatch error in ChangesService (' . $event . '): ' . $wfEx->getMessage());
            }
        };
    }

    /**
     * Take the change's row lock for the rest of the transaction, so two writes to the
     * same change happen one after the other. A missing row locks nothing;
     * loadJoined() then reports the 404.
     *
     * @param int $changeId  the change
     */
    private static function lockRow(PDO $conn, int $changeId): void
    {
        $conn->prepare("SELECT id FROM changes WHERE id = ? FOR UPDATE")->execute([$changeId]);
    }

    /**
     * May the actor access this row of a tenant-scoped table (by its company)?
     * Generic mirror of ProblemsService::canAccessTenantRow. $table is a
     * developer literal, never user input.
     *
     * @param string $table  a tenant-scoped table name written in code - never user input
     * @param int $rowId  the row's id in that table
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
     * Load the joined change row (with lookup + people display names), enforcing
     * the actor's company scope; 404 if the change is unknown OR outside scope
     * (indistinguishable, by design). NULL tenant_id normalises to the Default
     * company. No-op at N=1.
     *
     * @param int $changeId  the change to load
     */
    private static function loadJoined(PDO $conn, ActorContext $ctx, int $changeId): array
    {
        $stmt = $conn->prepare(
            "SELECT c.*,
                    ct.name AS type_name,
                    cs.name AS status_name, cs.stage AS status_stage, cs.is_closed AS status_is_closed,
                    cp.name AS priority_name,
                    ci.name AS impact_name,
                    cc.name AS category_name,
                    rq.full_name AS requester_name,
                    asg.full_name AS assigned_to_name,
                    ap.full_name AS approver_name
             FROM changes c
             LEFT JOIN change_types      ct  ON ct.id = c.change_type_id
             LEFT JOIN change_statuses   cs  ON cs.id = c.status_id
             LEFT JOIN change_priorities cp  ON cp.id = c.priority_id
             LEFT JOIN change_impacts    ci  ON ci.id = c.impact_id
             LEFT JOIN change_categories cc  ON cc.id = c.category_id
             LEFT JOIN analysts          rq  ON rq.id = c.requester_id
             LEFT JOIN analysts          asg ON asg.id = c.assigned_to_id
             LEFT JOIN analysts          ap  ON ap.id = c.approver_id
             WHERE c.id = ?"
        );
        $stmt->execute([$changeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('not_found', 'not_found', 'Change not found.');
        }
        if ($ctx->companyScope !== null && isMultiTenant($conn)) {
            $tid = $row['tenant_id'] === null ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
            if (!in_array($tid, $ctx->companyScope, true)) {
                throw new ServiceError('not_found', 'not_found', 'Change not found.');
            }
        }
        return $row;
    }

    /**
     * Records one action or field change in the change's audit trail.
     *
     * @param int $changeId  the change the entry belongs to
     * @param string $actionType  change_audit.action_type, e.g. 'field_change', 'status_change', 'comment', 'cab_vote'
     * @param ?string $field  the field label shown in the trail, e.g. 'Status'; null for a comment
     * @param ?string $old  the value before, as shown
     * @param ?string $new  the value after, as shown
     */
    private static function auditWrite(PDO $conn, int $changeId, int $analystId, string $actionType, ?string $field, ?string $old, ?string $new): void
    {
        $conn->prepare(
            "INSERT INTO change_audit (change_id, analyst_id, action_type, field_name, old_value, new_value, created_datetime)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
        )->execute([$changeId, $analystId, $actionType, $field, $old, $new]);
    }

    /**
     * Resolve a change lookup (type/status/priority/impact) by name or id from
     * input keys "<key>" / "<key>_id". Strict: unknown values are a 422. Returns
     * [id, name, extraCol?] or null when neither key was sent.
     *
     * @param array $in  the request fields
     * @param string $key  the input key, e.g. 'status' - '<key>_id' takes an id, '<key>' a name
     * @param string $table  the lookup table, written in code - never user input
     * @param string $extraCol  a further integer column to return as the third element (e.g. 'is_closed'); '' for none
     */
    private static function resolveLookup(PDO $conn, array $in, string $key, string $table, string $extraCol = ''): ?array
    {
        $cols = 'id, name' . ($extraCol !== '' ? ", $extraCol" : '');
        if (isset($in[$key . '_id']) && $in[$key . '_id'] !== '' && $in[$key . '_id'] !== null) {
            $stmt = $conn->prepare("SELECT $cols FROM `$table` WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$in[$key . '_id']]);
        } elseif (isset($in[$key]) && trim((string)$in[$key]) !== '') {
            $stmt = $conn->prepare("SELECT $cols FROM `$table` WHERE name = ? LIMIT 1");
            $stmt->execute([trim((string)$in[$key])]);
        } else {
            return null;
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('validation', 'invalid_field', "Unknown $key: " . ($in[$key] ?? $in[$key . '_id']));
        }
        $out = [(int)$row['id'], $row['name']];
        if ($extraCol !== '') {
            $out[] = (int)$row[$extraCol];
        }
        return $out;
    }

    /**
     * The default row of a change lookup table: [id, name] or [null, null].
     *
     * This one never had the GH #79 name-lookup fault, but it shared the narrower
     * half: a default that has since been deactivated is absent from the dropdown,
     * so selecting it produces a change set to something nobody can choose. Same
     * ordering as the tickets fix and includes/services/tasks.php — is_active
     * filters, and falling back through display_order means there is always an
     * answer as long as one active row exists.
     *
     * @param string $table  the lookup table, written in code - never user input
     */
    private static function lookupDefault(PDO $conn, string $table): array
    {
        $row = $conn->query(
            "SELECT id, name FROM `$table` WHERE is_active = 1
             ORDER BY is_default DESC, display_order, id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        return $row ? [(int)$row['id'], $row['name']] : [null, null];
    }

    /**
     * The stage of a status (draft/awaiting/approved/implementing/done/stopped), or
     * null when it has not been classified. See includes/changes/approvals.php.
     *
     * @param ?int $statusId  a change_statuses id
     */
    private static function stageOf(PDO $conn, ?int $statusId): ?string
    {
        if ($statusId === null) {
            return null;
        }
        $s = $conn->prepare("SELECT stage FROM change_statuses WHERE id = ?");
        $s->execute([$statusId]);
        $stage = $s->fetchColumn();
        return changeStageIsValid($stage) ? $stage : null;
    }

    /**
     * Resolve an analyst id to its name; 422 if unknown/inactive (mirrors apiResolveAnalyst).
     *
     * @param int $analystId  the analyst to look up (a requester, assignee, approver or CAB member) - not the actor
     */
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

    /**
     * Parse a change's date as a wall-clock 'Y-m-d H:i:s' (serviceWallClockDateTime; 422 on an offset or garbage).
     *
     * @param string $value  the date or date-time from the request, local and without a time zone
     * @param string $field  the request field name, used in the error message
     */
    private static function parseDate(string $value, string $field): string
    {
        // Every date a change stores (work, outage, PIR windows) is a wall-clock time,
        // shown exactly as typed - never read as UTC and converted (GH #375).
        return (string)serviceWallClockDateTime($value, $field);
    }

    /**
     * Fire change.approved (best-effort; the engine swallows its own errors).
     *
     * @param int $changeId  the change that was approved
     * @param ?string $title  the change's title
     * @param ?string $riskLevel  the change's risk level, e.g. 'High'
     * @param ?int $approverId  the change's named approver, or null
     * @param string $route  how it was approved (the round's route)
     */
    private static function approvedDispatch(int $changeId, ?string $title, ?string $riskLevel, ?int $approverId, string $route = 'cab'): void
    {
        try {
            WorkflowEngine::dispatch('change.approved', [
                'change'   => ['id' => $changeId, 'title' => $title, 'risk' => $riskLevel],
                'approver' => ['id' => $approverId],
                'round'    => ['route' => $route],   // cab | approver | manual | override | pre_authorised - so a rule can tell them apart
            ]);
        } catch (Exception $wfEx) {
            error_log('Workflow dispatch error in ChangesService: ' . $wfEx->getMessage());
        }
    }

    // ─── Reads for a reader (MCP expansion Wave 2, wiki MCP-Expansion-Design) ───────────
    //
    // A reader is ['analyst_id' => int, 'company_scope' => ?int[]] - the analyst, and for an
    // API key its companies (narrowed, never widened: readerCompanyScope()). Module access is
    // the caller's to check (mcpToolAllowed(): module 'changes'). Changes have the company
    // rule only (analystCanAccessChange()); linked tickets add the department rule.
    // TRAP: the tools must not read changes with SQL of their own - these are the reads.

    /** "CHG-0042" for change 42, as the screens and the REST API write it. */
    public static function reference(int $id): string
    {
        return 'CHG-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    }

    /** A change id from "42", "CHG-42", "chg-0042"; 0 when it is not one. */
    public static function idFromReference(string $ref): int
    {
        return preg_match('/^\s*(?:chg-?)?0*(\d{1,9})\s*$/i', $ref, $m) ? (int)$m[1] : 0;
    }

    /** May this reader read this change? Its company, within the reader's (and key's) companies. */
    public static function canRead(PDO $conn, array $reader, int $id): bool
    {
        if ($id <= 0) return false;
        [$cSql, $cArgs] = readerCompanySql($conn, $reader, 'c.tenant_id');
        $st = $conn->prepare("SELECT 1 FROM changes c WHERE c.id = ?$cSql");
        $st->execute(array_merge([$id], $cArgs));
        return (bool)$st->fetchColumn();
    }

    /**
     * One change in full, or null when the reader may not see it.
     *
     * @return ?array the change's fields (names, not ids), 'description_text', 'reason_text',
     *                'rollback_text' (plain text), 'cab' (name, required, vote, when),
     *                'tickets' (number, subject, status, sensitivity - the reader's departments
     *                and companies only), 'cis' (names, or only a count without CMDB access)
     */
    public static function summaryFor(PDO $conn, array $reader, int $id): ?array
    {
        if (!self::canRead($conn, $reader, $id)) return null;
        $st = $conn->prepare("SELECT c.id, c.title, c.tenant_id, ct.name AS change_type, cs.name AS status, cs.stage, cs.is_closed,
                                     cp.name AS priority, ci.name AS impact, c.risk_level, c.risk_score,
                                     c.work_start_datetime, c.work_end_datetime, c.outage_start_datetime, c.outage_end_datetime,
                                     c.description, c.reason_for_change, c.rollback_plan, c.cab_required, c.approval_datetime,
                                     req.full_name AS requester, asg.full_name AS assignee, apr.full_name AS approver,
                                     c.created_datetime
                                FROM changes c
                           LEFT JOIN change_types ct ON ct.id = c.change_type_id
                           LEFT JOIN change_statuses cs ON cs.id = c.status_id
                           LEFT JOIN change_priorities cp ON cp.id = c.priority_id
                           LEFT JOIN change_impacts ci ON ci.id = c.impact_id
                           LEFT JOIN analysts req ON req.id = c.requester_id
                           LEFT JOIN analysts asg ON asg.id = c.assigned_to_id
                           LEFT JOIN analysts apr ON apr.id = c.approver_id
                               WHERE c.id = ?");
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return null;
        $plain = fn($html) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", (string)$html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $c['reference'] = self::reference($id);
        $c['description_text'] = $plain($c['description']);
        $c['reason_text'] = $plain($c['reason_for_change']);
        $c['rollback_text'] = $plain($c['rollback_plan']);
        unset($c['description'], $c['reason_for_change'], $c['rollback_plan']);

        $cab = $conn->prepare("SELECT a.full_name AS name, m.is_required, m.vote, m.vote_datetime
                                 FROM change_cab_members m LEFT JOIN analysts a ON a.id = m.analyst_id
                                WHERE m.change_id = ? ORDER BY m.is_required DESC, a.full_name");
        $cab->execute([$id]);
        $c['cab'] = $cab->fetchAll(PDO::FETCH_ASSOC);

        $c['tickets'] = [];
        try {
            require_once __DIR__ . '/../ticket_department_scope.php';
            require_once __DIR__ . '/../ticket_sensitivity.php';
            [$dSql, $dArgs] = ticketDepartmentScopeSql($conn, (int)$reader['analyst_id'], 't');
            [$tSql, $tArgs] = readerCompanySql($conn, $reader, 't.tenant_id');
            $sens = ticketSensitivityReady($conn) ? 't.sensitivity' : "'normal'";
            $tk = $conn->prepare("SELECT t.id, t.ticket_number, t.subject, ts.name AS status, $sens AS sensitivity
                                    FROM change_tickets x JOIN tickets t ON t.id = x.ticket_id
                               LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                                   WHERE x.change_id = ? AND t.deleted_datetime IS NULL$dSql$tSql
                                ORDER BY t.created_datetime DESC LIMIT 25");
            $tk->execute(array_merge([$id], $dArgs, $tArgs));
            $c['tickets'] = $tk->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { /* change_tickets not created yet */ }

        $c['cis'] = ['count' => 0, 'names' => null];
        try {
            $n = $conn->prepare("SELECT o.name FROM change_cmdb_objects x JOIN cmdb_objects o ON o.id = x.cmdb_object_id WHERE x.change_id = ? ORDER BY o.name LIMIT 20");
            $n->execute([$id]);
            $names = $n->fetchAll(PDO::FETCH_COLUMN);
            $c['cis'] = ['count' => count($names),
                         'names' => analystCanAccessModule($conn, (int)$reader['analyst_id'], 'cmdb') ? $names : null];
        } catch (Throwable $e) { /* CMDB links not created yet */ }
        return $c;
    }

    /**
     * Open changes in their work window now, or starting within $days - soonest first.
     *
     * @param int $days  1-90
     * @return array rows: id, reference, title, status, stage, priority, risk_level, work and outage
     *               windows, assignee, in_window (bool)
     */
    public static function upcomingFor(PDO $conn, array $reader, int $days = 7): array
    {
        $days = max(1, min(90, $days));
        [$cSql, $cArgs] = readerCompanySql($conn, $reader, 'c.tenant_id');
        $st = $conn->prepare("SELECT c.id, c.title, cs.name AS status, cs.stage, cp.name AS priority, c.risk_level,
                                     c.work_start_datetime, c.work_end_datetime, c.outage_start_datetime, c.outage_end_datetime,
                                     asg.full_name AS assignee,
                                     (c.work_start_datetime <= UTC_TIMESTAMP() AND (c.work_end_datetime IS NULL OR c.work_end_datetime >= UTC_TIMESTAMP())) AS in_window
                                FROM changes c
                           LEFT JOIN change_statuses cs ON cs.id = c.status_id
                           LEFT JOIN change_priorities cp ON cp.id = c.priority_id
                           LEFT JOIN analysts asg ON asg.id = c.assigned_to_id
                               WHERE COALESCE(cs.is_closed, 0) = 0 AND c.work_start_datetime IS NOT NULL
                                 AND c.work_start_datetime <= UTC_TIMESTAMP() + INTERVAL ? DAY
                                 AND (c.work_end_datetime IS NULL OR c.work_end_datetime >= UTC_TIMESTAMP())$cSql
                            ORDER BY c.work_start_datetime, c.id LIMIT 50");
        $st->execute(array_merge([$days], $cArgs));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['reference'] = self::reference((int)$r['id']); $r['in_window'] = (bool)$r['in_window']; }
        return $rows;
    }

    /**
     * Changes waiting for this analyst: the approver of a change awaiting approval, or a CAB
     * member who has not voted. Shared by the MCP tool my_approvals.
     *
     * @return array rows: id, reference, title, created_datetime, work_start_datetime, priority,
     *               requester, as_approver (bool), as_cab (bool)
     */
    public static function awaitingFor(PDO $conn, array $reader): array
    {
        $me = (int)$reader['analyst_id'];
        [$cSql, $cArgs] = readerCompanySql($conn, $reader, 'c.tenant_id');
        $st = $conn->prepare("SELECT c.id, c.title, c.created_datetime, c.work_start_datetime, cp.name AS priority,
                                     req.full_name AS requester,
                                     (c.approver_id = ?) AS as_approver,
                                     EXISTS (SELECT 1 FROM change_cab_members m WHERE m.change_id = c.id AND m.analyst_id = ? AND m.vote IS NULL) AS as_cab
                                FROM changes c
                           LEFT JOIN change_statuses cs ON cs.id = c.status_id
                           LEFT JOIN change_priorities cp ON cp.id = c.priority_id
                           LEFT JOIN analysts req ON req.id = c.requester_id
                               WHERE cs.stage = 'awaiting'
                                 AND (c.approver_id = ? OR EXISTS (SELECT 1 FROM change_cab_members m2 WHERE m2.change_id = c.id AND m2.analyst_id = ? AND m2.vote IS NULL))
                                 $cSql
                            ORDER BY c.work_start_datetime IS NULL, c.work_start_datetime, c.created_datetime LIMIT 25");
        $st->execute(array_merge([$me, $me, $me, $me], $cArgs));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['reference'] = self::reference((int)$r['id']); $r['as_approver'] = (bool)$r['as_approver']; $r['as_cab'] = (bool)$r['as_cab']; }
        return $rows;
    }
}
