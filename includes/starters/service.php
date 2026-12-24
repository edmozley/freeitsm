<?php
/**
 * Starters & leavers - the service (4.6.0).
 *
 * Everything that has to happen when someone joins, moves or leaves: accounts,
 * kit, access, the jobs each team does, on the right days.
 *
 * 🔑 THIS MODULE IS BUILT FROM OTHER MODULES. It owns only what nothing else
 * holds - who, which kind, which date, which template - and drives the rest
 * through their own services, so every rule those modules enforce still applies
 * and nothing is written twice:
 *
 *   the work        TasksService::saveTask - one parent task for the case, one
 *                   subtask per template step, due relative to the case's date.
 *                   Progress is READ from those tasks, never stored here twice.
 *   checklists      ChecklistsService::attachTemplateToTask, per step
 *   kit             AssetsService::assignUser / unassignUser (custody, with its
 *                   history and asset.assigned / asset.unassigned events), and
 *                   AssetsService::updateFields for a status - Retired included
 *   leaving         userActiveSets() (includes/users.php), shared with the
 *                   person screen
 *   automation      WorkflowEngine::dispatch - jml.case_created,
 *                   jml.case_completed and jml.steps_finished (discussion #548),
 *                   so a workflow can email, raise a ticket or post to chat
 *                   without any code here; a template can also mark its case
 *                   done when every step is finished (checkFinished)
 *   the person      People shows a section from casesForPerson()
 *
 * The tables are in database/freeitsm.sql (jml_*). Pages and endpoints are thin:
 * they authorise and call this class.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../users.php';
require_once __DIR__ . '/../services/tasks.php';
require_once __DIR__ . '/../services/assets.php';
require_once __DIR__ . '/../services/checklists.php';
require_once __DIR__ . '/../i18n.php';
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';

/** The three kinds of case. */
enum JmlKind: string
{
    case Starter = 'starter';
    case Mover   = 'mover';
    case Leaver  = 'leaver';
}

/** Where a case is: open while the work goes on; done; or cancelled. */
enum JmlStatus: string
{
    case Open      = 'open';
    case Done      = 'done';
    case Cancelled = 'cancelled';
}

final class StartersService
{
    /** Has Database Verification created the tables yet? */
    public static function ready(PDO $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try { $conn->query("SELECT 1 FROM jml_cases LIMIT 0"); $conn->query("SELECT 1 FROM jml_template_steps LIMIT 0"); return $ok = true; }
        catch (Throwable) { return $ok = false; }
    }

    // ======================================================================
    //  Templates - what happens for a kind of change
    // ======================================================================

    /**
     * The templates on offer, with their steps.
     *
     * @param ?string $kind  only this kind (starter | mover | leaver)
     * @param bool $activeOnly  leave out templates switched off
     */
    public static function templates(PDO $conn, ?string $kind = null, bool $activeOnly = false): array
    {
        $where = ['1=1']; $args = [];
        if ($kind !== null) { $where[] = 't.kind = ?'; $args[] = $kind; }
        if ($activeOnly) $where[] = 't.is_active = 1';
        $st = $conn->prepare("SELECT t.*, f.title AS form_title FROM jml_templates t LEFT JOIN forms f ON f.id = t.form_id
                               WHERE " . implode(' AND ', $where) . " ORDER BY t.kind, t.display_order, t.name");
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $t['id'] = (int)$t['id'];
            $t['is_active'] = (bool)(int)$t['is_active'];
            $t['form_id'] = $t['form_id'] !== null ? (int)$t['form_id'] : null;
            $t['match_rule'] = $t['match_rule'] ? json_decode($t['match_rule'], true) : null;
            $t['ticket_type_id'] = isset($t['ticket_type_id']) && $t['ticket_type_id'] !== null ? (int)$t['ticket_type_id'] : null;   // GH #316
            $t['email_requester'] = !empty($t['email_requester']);
            $t['auto_done'] = !empty($t['auto_done']);   // discussion #548
            $t['steps'] = self::steps($conn, $t['id']);
            $out[] = $t;
        }
        return $out;
    }

    /** A template's steps, in order, with the team, analyst and checklist names and the "only if" rule decoded. */
    public static function steps(PDO $conn, int $templateId): array
    {
        $st = $conn->prepare(
            "SELECT s.*, tm.name AS team_name, a.full_name AS analyst_name, ct.title AS checklist_name
               FROM jml_template_steps s
          LEFT JOIN teams tm ON tm.id = s.assigned_team_id
          LEFT JOIN analysts a ON a.id = s.assigned_analyst_id
          LEFT JOIN checklist_templates ct ON ct.id = s.checklist_template_id
              WHERE s.template_id = ? ORDER BY s.display_order, s.id"
        );
        $st->execute([$templateId]);
        return array_map(function ($s) {
            foreach (['id', 'template_id', 'assigned_team_id', 'assigned_analyst_id', 'due_offset_days', 'checklist_template_id', 'display_order'] as $k) {
                $s[$k] = $s[$k] === null ? null : (int)$s[$k];
            }
            $s['condition_rule'] = !empty($s['condition_rule']) ? json_decode($s['condition_rule'], true) : null;
            return $s;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The operators a rule may use - the Forms show/hide ones, plus "any of" and "none of" (discussion #546). */
    const RULE_OPS = ['equals', 'not_equals', 'any_of', 'none_of', 'contains', 'is_not_empty', 'is_empty'];

    /**
     * A rule as stored: {match, rules:[{question, op, value}]} with blank rows
     * dropped, or null for "always". Questions are labels (see rawAnswers()).
     *
     * @param mixed $rule  as sent by the editor: array or JSON
     */
    public static function cleanRule($rule): ?string
    {
        if (is_string($rule)) $rule = json_decode($rule, true);
        if (!is_array($rule)) return null;
        $rows = [];
        foreach ((array)($rule['rules'] ?? []) as $r) {
            $q = trim((string)($r['question'] ?? ''));
            if ($q === '') continue;
            $op = in_array($r['op'] ?? '', self::RULE_OPS, true) ? $r['op'] : 'equals';
            $rows[] = ['question' => mb_substr($q, 0, 255), 'op' => $op, 'value' => mb_substr(trim((string)($r['value'] ?? '')), 0, 500)];
        }
        if (!$rows) return null;
        return json_encode(['match' => ($rule['match'] ?? '') === 'any' ? 'any' : 'all', 'rules' => $rows]);
    }

    /**
     * Create or update a template and replace its steps. Changing a template
     * never touches cases already made from it - their tasks are already set.
     *
     * @param array $in  id?, kind, name, description, is_active, form_id?, match_rule?,
     *                   steps:[{title, description, assigned_team_id, assigned_analyst_id,
     *                   due_offset_days, checklist_template_id, condition_rule?}]
     * @return int  the template's id
     */
    public static function saveTemplate(PDO $conn, ActorContext $ctx, array $in): int
    {
        $kind = JmlKind::tryFrom((string)($in['kind'] ?? ''));
        if (!$kind) throw new ServiceError('validation', 'invalid_field', 'Choose whether this template is for starters, movers or leavers.');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the template a name.');
        $formId = !empty($in['form_id']) ? (int)$in['form_id'] : null;
        if ($formId) {
            $f = $conn->prepare("SELECT 1 FROM forms WHERE id = ?");
            $f->execute([$formId]);
            if (!$f->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That form no longer exists.');
        }
        // Rules and "only if" need answers to test - without a form they are dropped.
        $match = $formId ? self::cleanRule($in['match_rule'] ?? null) : null;
        // GH #316: what ticket steps get. Saved only once Database Verification has added the columns.
        $tkCols = self::ticketsReady($conn);
        $ticketTypeId = !empty($in['ticket_type_id']) ? (int)$in['ticket_type_id'] : null;
        if ($ticketTypeId) {
            $tt = $conn->prepare("SELECT 1 FROM ticket_types WHERE id = ?");
            $tt->execute([$ticketTypeId]);
            if (!$tt->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That ticket type no longer exists.');
        }
        $emailRequester = !empty($in['email_requester']) ? 1 : 0;
        $steps = is_array($in['steps'] ?? null) ? $in['steps'] : [];
        $clean = [];
        foreach ($steps as $s) {
            $title = trim((string)($s['title'] ?? ''));
            if ($title === '') continue;
            $clean[] = [
                'title'   => mb_substr($title, 0, 255),
                'desc'    => trim((string)($s['description'] ?? '')) ?: null,
                'team'    => !empty($s['assigned_team_id']) ? (int)$s['assigned_team_id'] : null,
                'analyst' => !empty($s['assigned_analyst_id']) ? (int)$s['assigned_analyst_id'] : null,
                'offset'  => max(-365, min(365, (int)($s['due_offset_days'] ?? 0))),
                'list'    => !empty($s['checklist_template_id']) ? (int)$s['checklist_template_id'] : null,
                'rule'    => $formId ? self::cleanRule($s['condition_rule'] ?? null) : null,
                // GH #316: a task (a subtask of the case, as always) or a ticket; ticket steps with the same name are one ticket.
                'raise'   => ($s['raise_as'] ?? '') === 'ticket' ? 'ticket' : 'task',
                'tname'   => ($s['raise_as'] ?? '') === 'ticket' ? (mb_substr(trim((string)($s['ticket_name'] ?? '')), 0, 100) ?: null) : null,
            ];
        }

        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();
        try {
            $id = !empty($in['id']) ? (int)$in['id'] : 0;
            $desc = trim((string)($in['description'] ?? '')) ?: null;
            if ($id) {
                $conn->prepare("UPDATE jml_templates SET kind = ?, name = ?, description = ?, is_active = ?, form_id = ?, match_rule = ? WHERE id = ?")
                     ->execute([$kind->value, mb_substr($name, 0, 150), $desc, !empty($in['is_active']) ? 1 : 0, $formId, $match, $id]);
                if ($tkCols) $conn->prepare("UPDATE jml_templates SET ticket_type_id = ?, email_requester = ? WHERE id = ?")->execute([$ticketTypeId, $emailRequester, $id]);
                $conn->prepare("DELETE FROM jml_template_steps WHERE template_id = ?")->execute([$id]);
            } else {
                $conn->prepare("INSERT INTO jml_templates (kind, name, description, is_active, form_id, match_rule) VALUES (?, ?, ?, ?, ?, ?)")
                     ->execute([$kind->value, mb_substr($name, 0, 150), $desc, array_key_exists('is_active', $in) && empty($in['is_active']) ? 0 : 1, $formId, $match]);
                $id = (int)$conn->lastInsertId();
                if ($tkCols) $conn->prepare("UPDATE jml_templates SET ticket_type_id = ?, email_requester = ? WHERE id = ?")->execute([$ticketTypeId, $emailRequester, $id]);
            }
            // Discussion #548: mark the case done when every step is finished.
            if (self::finishedReady($conn)) {
                $conn->prepare("UPDATE jml_templates SET auto_done = ? WHERE id = ?")->execute([!empty($in['auto_done']) ? 1 : 0, $id]);
            }
            $ins = $conn->prepare("INSERT INTO jml_template_steps (template_id, title, description, assigned_team_id, assigned_analyst_id, due_offset_days, checklist_template_id, condition_rule, display_order"
                                   . ($tkCols ? ', raise_as, ticket_name' : '') . ")
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?" . ($tkCols ? ', ?, ?' : '') . ")");
            foreach ($clean as $i => $s) {
                $vals = [$id, $s['title'], $s['desc'], $s['team'], $s['analyst'], $s['offset'], $s['list'], $s['rule'], $i];
                if ($tkCols) { $vals[] = $s['raise']; $vals[] = $s['tname']; }
                $ins->execute($vals);
            }
            if ($own) $conn->commit();
            return $id;
        } catch (Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    /** Delete a template. Cases made from it keep their tasks; they just forget the template. */
    public static function deleteTemplate(PDO $conn, int $id): void
    {
        $conn->prepare("DELETE FROM jml_templates WHERE id = ?")->execute([$id]);
    }

    // ======================================================================
    //  Cases
    // ======================================================================

    /**
     * Open a case: record who and when, then make the work - a parent task and
     * a subtask per template step - through TasksService, attach each step's
     * checklist through ChecklistsService, and tell Workflows.
     *
     * 🔑 NO OUTER TRANSACTION, deliberately. The task and checklist services fire
     * their own workflow events as they go; wrapping them would let a workflow
     * act on a task that is then rolled back. The case row is written first, so
     * a failure part-way leaves a case that says what it has, never tasks that
     * belong to nothing. A step that cannot be added is written to the case's
     * history and reported in $warnings; the other steps still go in, and the
     * case is still returned, so nobody opens it twice.
     *
     * @param array $in  kind, effective_date (Y-m-d), template_id?, notes?, owner_analyst_id?,
     *                   and the person: user_id, OR person_name (+ person_email, job_title) for
     *                   a starter not yet in Users; manager_user_id?
     * @param array $warnings  filled with one line per step that could not be added
     * @return int  the case's id
     */
    public static function createCase(PDO $conn, ActorContext $ctx, array $in, array &$warnings = []): int
    {
        $kind = JmlKind::tryFrom((string)($in['kind'] ?? ''));
        if (!$kind) throw new ServiceError('validation', 'invalid_field', 'Choose a starter, a mover or a leaver.');
        $date = (string)($in['effective_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
            throw new ServiceError('validation', 'invalid_field', 'Choose the date - the first day, the move, or the last day.');
        }

        // The person: someone in Users, or a name. A starter is not in Users yet; a
        // mover or leaver may never have been (5.11.0 - a supporter of the project
        // had leavers who were not): the case is then its steps, with no kit and no
        // account to switch off until Link joins it to somebody.
        $userId = !empty($in['user_id']) ? (int)$in['user_id'] : null;
        $user = null;
        if ($userId) {
            if ($ctx->actorId > 0 && !analystCanAccessUser($conn, $ctx->actorId, $userId)) {
                throw new ServiceError('not_found', 'not_found', 'Person not found.');
            }
            $st = $conn->prepare("SELECT id, display_name, email, job_title, tenant_id, manager_id FROM users WHERE id = ?");
            $st->execute([$userId]);
            $user = $st->fetch(PDO::FETCH_ASSOC);
            if (!$user) throw new ServiceError('not_found', 'not_found', 'Person not found.');
        }
        $name = $user ? trim((string)($user['display_name'] ?: $user['email'])) : trim((string)($in['person_name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the person\'s name.');

        // The company: the person's own, the one the analyst is working in, or -
        // from a form - the requester's (passed in by openFromSubmission()).
        $tenantId = $user ? ($user['tenant_id'] !== null ? (int)$user['tenant_id'] : null)
                          : ($ctx->actorId > 0 ? getActiveTenantId($conn, $ctx->actorId)
                                               : (isset($in['_tenant_id']) ? (int)$in['_tenant_id'] : null));
        $submissionId = !empty($in['form_submission_id']) ? (int)$in['form_submission_id'] : null;

        $template = null;
        if (!empty($in['template_id'])) {
            $st = $conn->prepare("SELECT * FROM jml_templates WHERE id = ? AND kind = ?");
            $st->execute([(int)$in['template_id'], $kind->value]);
            $template = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$template) throw new ServiceError('validation', 'invalid_field', 'That template is not for this kind of case.');
        }

        $conn->prepare(
            "INSERT INTO jml_cases (tenant_id, kind, user_id, person_name, person_email, job_title, manager_user_id,
                                    effective_date, status, template_id, notes, owner_analyst_id, created_by" . ($submissionId ? ', form_submission_id' : '') . ")
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', ?, ?, ?, ?" . ($submissionId ? ', ?' : '') . ")"
        )->execute(array_merge([
            $tenantId, $kind->value, $userId, mb_substr($name, 0, 255),
            $user ? ($user['email'] ?: null) : (trim((string)($in['person_email'] ?? '')) ?: null),
            mb_substr(trim((string)($in['job_title'] ?? ($user['job_title'] ?? ''))), 0, 150) ?: null,
            !empty($in['manager_user_id']) ? (int)$in['manager_user_id'] : ($user && $user['manager_id'] ? (int)$user['manager_id'] : null),
            $date, $template ? (int)$template['id'] : null,
            trim((string)($in['notes'] ?? '')) ?: null,
            !empty($in['owner_analyst_id']) ? (int)$in['owner_analyst_id'] : ($ctx->actorId > 0 ? $ctx->actorId : null),
            $ctx->actorId > 0 ? $ctx->actorId : null,
        ], $submissionId ? [$submissionId] : []));
        $caseId = (int)$conn->lastInsertId();
        self::audit($conn, $caseId, $ctx, 'case_created', null, $kind->value . ' ' . $date);

        // The work, in Tasks. The parent is due on the case's date; each step is
        // due its offset from it (negative = before).
        $parent = TasksService::saveTask($conn, $ctx, [
            'title'       => self::taskTitle($kind, $name, $date, $loc = self::writeLocale($conn, $ctx, !empty($in['owner_analyst_id']) ? (int)$in['owner_analyst_id'] : null)),
            'description' => self::taskDescription($caseId, [], $loc),
            'due_date'    => $date,
            'tenant_id'   => $tenantId,
            'assigned_analyst_id' => !empty($in['owner_analyst_id']) ? (int)$in['owner_analyst_id'] : ($ctx->actorId > 0 ? $ctx->actorId : null),
        ]);
        $parentId = (int)$parent['id'];
        $conn->prepare("UPDATE jml_cases SET parent_task_id = ? WHERE id = ?")->execute([$parentId, $caseId]);

        if ($template) self::applyTemplate($conn, $ctx, $caseId, $warnings);

        WorkflowEngine::dispatch('jml.case_created', ['jml_case' => self::eventPayload($conn, $caseId)]);
        return $caseId;
    }

    /**
     * Add the case's template steps as subtasks - or, when the template asks
     * questions that have not been answered yet, put its form on the case's task
     * and wait (steps_pending) until they are; taskFormSubmitted() comes back here.
     *
     * Each step: skipped when its "only if" is not met by the answers; its title
     * and description have {Question} filled from them; due its offset from the
     * date; its checklist attached. The parent task's description gains the
     * answers, so whoever works in Tasks has them to hand.
     *
     * @param array $warnings  filled with one line per step that could not be added
     */
    public static function applyTemplate(PDO $conn, ActorContext $ctx, int $caseId, array &$warnings = []): void
    {
        $c = self::loadForActor($conn, $ctx, $caseId);
        if (!$c['template_id'] || !$c['parent_task_id']) return;
        $st = $conn->prepare("SELECT * FROM jml_templates WHERE id = ?");
        $st->execute([$c['template_id']]);
        $template = $st->fetch(PDO::FETCH_ASSOC);
        if (!$template) return;

        $submissionId = $c['form_submission_id'] ? (int)$c['form_submission_id'] : null;
        if (!empty($template['form_id']) && !$submissionId) {
            // The questions come first. Forms on tasks (Tasks -> Settings) lets the
            // analyst answer them on the case's own task; without it the case page
            // says how to switch it on.
            require_once __DIR__ . '/../services/task_forms.php';
            $conn->prepare("UPDATE jml_cases SET steps_pending = 1 WHERE id = ?")->execute([$caseId]);
            if (TaskForms::enabled($conn) && TaskForms::columnsReady($conn)) {
                try {
                    TaskForms::add($conn, $ctx, (int)$c['parent_task_id'], (int)$template['form_id'], true, 'block');
                } catch (ServiceError $e) {
                    if ($e->kind !== 'conflict') $warnings[] = 'The questions could not be put on the task: ' . $e->getMessage();
                }
            }
            self::audit($conn, $caseId, $ctx, 'steps_pending', null, null);
            return;
        }

        $answers = $submissionId ? self::answers($conn, $submissionId) : [];
        $raw = $submissionId ? self::rawAnswers($conn, $submissionId) : [];
        $fill = fn(?string $text) => $text === null ? null : self::fillAnswers($text, $answers, $c);
        $added = 0; $skipped = 0;
        $ticketGroups = [];   // GH #316: ticket name (or one step's own key) => its steps, in template order
        $canTicket = self::ticketsReady($conn);
        foreach (self::steps($conn, (int)$template['id']) as $step) {
            if (!self::ruleMet($step['condition_rule'], $raw)) { $skipped++; continue; }
            if ($canTicket && ($step['raise_as'] ?? 'task') === 'ticket') {
                $key = trim((string)($step['ticket_name'] ?? '')) !== '' ? 'n:' . mb_strtolower(trim((string)$step['ticket_name'])) : 's:' . $step['id'];
                $ticketGroups[$key][] = $step;
                continue;
            }
            if (self::addTaskStep($conn, $ctx, $c, $caseId, $step, $fill, $warnings)) $added++;
        }
        foreach ($ticketGroups as $group) {
            $added += self::raiseTicket($conn, $ctx, $c, $caseId, $template, $group, $fill, $answers, $warnings);
        }
        $conn->prepare("UPDATE jml_cases SET steps_pending = 0 WHERE id = ?")->execute([$caseId]);
        if ($answers) {
            TasksService::saveTask($conn, $ctx, ['id' => (int)$c['parent_task_id'], 'description' => self::taskDescription($caseId, $answers, self::writeLocale($conn, $ctx, $c['owner_analyst_id'] ? (int)$c['owner_analyst_id'] : null))]);
        }
        self::audit($conn, $caseId, $ctx, 'steps_added', $skipped ? (string)$skipped : null, (string)$added);
    }

    /**
     * One template step as a subtask of the case's task - due its offset from the date, its
     * checklist attached. A failure is written to the case's history and to $warnings.
     *
     * @param callable $fill  fills {Question} and the case's own codes in a step's text
     * @return bool  whether the task was made
     */
    private static function addTaskStep(PDO $conn, ActorContext $ctx, array $c, int $caseId, array $step, callable $fill, array &$warnings): bool
    {
            try {
                $due = (new DateTimeImmutable($c['effective_date']))->modify(sprintf('%+d days', $step['due_offset_days']))->format('Y-m-d');
                $sub = TasksService::saveTask($conn, $ctx, array_filter([
                    'title'               => mb_substr((string)$fill($step['title']), 0, 255),
                    'description'         => $fill($step['description']),
                    'parent_task_id'      => (int)$c['parent_task_id'],
                    'due_date'            => $due,
                    'assigned_team_id'    => $step['assigned_team_id'],
                    'assigned_analyst_id' => $step['assigned_analyst_id'],
                ], fn($v) => $v !== null));
                if ($step['checklist_template_id']) {
                    ChecklistsService::attachTemplateToTask($conn, $ctx, (int)$sub['id'], $step['checklist_template_id']);
                }
                return true;
            } catch (ServiceError $e) {
                self::audit($conn, $caseId, $ctx, 'step_failed', $step['title'], $e->getMessage());
                $warnings[] = I18n::tFor($ctx->locale, 'starters.written.step_failed', ['step' => $step['title'], 'error' => $e->getMessage()]);
                return false;
            }
    }

    // ======================================================================
    //  Steps raised as tickets (GH #316)
    // ======================================================================

    /** Are the GH #316 columns and table there yet (Database Verification)? Cached per request. */
    public static function ticketsReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $conn->query("SELECT raise_as, ticket_name FROM jml_template_steps LIMIT 0");
            $conn->query("SELECT ticket_type_id, email_requester FROM jml_templates LIMIT 0");
            $conn->query("SELECT mute_requester FROM jml_case_tickets LIMIT 0");
            return $ready = true;
        } catch (Throwable $e) {
            return $ready = false;
        }
    }

    /**
     * Who a case's tickets are raised for. A ticket must have a requester, so: whoever
     * asked for the case - the person who submitted its form in the portal - else the
     * case's manager, else the person themselves once they are in Users. Null when none
     * of them exists; the steps are then added as tasks instead.
     */
    private static function ticketRequester(PDO $conn, array $c): ?int
    {
        $ids = [];
        if (!empty($c['form_submission_id'])) {
            try {
                $st = $conn->prepare("SELECT submitted_by_user_id FROM form_submissions WHERE id = ?");
                $st->execute([(int)$c['form_submission_id']]);
                $ids[] = (int)($st->fetchColumn() ?: 0);
            } catch (Throwable $e) { /* no portal submitter column on an old install */ }
        }
        $ids[] = (int)($c['manager_user_id'] ?? 0);
        $ids[] = (int)($c['user_id'] ?? 0);
        $chk = $conn->prepare("SELECT 1 FROM users WHERE id = ?");
        foreach ($ids as $id) {
            if ($id <= 0) continue;
            $chk->execute([$id]);
            if ($chk->fetchColumn()) return $id;
        }
        return null;
    }

    /** The one department a team belongs to, or null (none, or several - then the company's default applies). */
    private static function teamDepartment(PDO $conn, ?int $teamId): ?int
    {
        if (!$teamId) return null;
        try {
            $st = $conn->prepare("SELECT department_id FROM department_teams WHERE team_id = ?");
            $st->execute([$teamId]);
            $d = $st->fetchAll(PDO::FETCH_COLUMN);
            return count($d) === 1 ? (int)$d[0] : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Raise ONE ticket for a group of ticket steps (the steps of the template sharing a
     * ticket name, or one step on its own) and link it to the case.
     *
     *  - subject: the ticket name (or the step's title), the person and the due date;
     *  - text: what it is for, a link to the case, each step and its description, the answers;
     *  - team and analyst: the first step's; department: that team's, when it has exactly one;
     *  - company: the case's; type: the template's ticket type, if it names one;
     *  - requester: ticketRequester(); none -> the steps become tasks, and the history says why;
     *  - scheduled (all day) on the earliest due date of its steps, so it is on the Calendar;
     *  - a checklist with one item per step, plus each step's own checklist template;
     *  - jml_case_tickets row, with the template's "email the requester" at this moment.
     *
     * Never stops the case opening: a ticket that cannot be raised is a warning and a
     * line in the history, like a task step that fails.
     *
     * @param array $group  the template steps of this ticket, in order
     * @param callable $fill  fills {Question} and the case's own codes in a step's text
     * @return int  the number of steps now in the case (the steps, if it fell back to tasks; 1 for the ticket)
     */
    private static function raiseTicket(PDO $conn, ActorContext $ctx, array $c, int $caseId, array $template, array $group, callable $fill, array $answers, array &$warnings): int
    {
        require_once __DIR__ . '/../services/tickets.php';
        $first = $group[0];
        $name = trim((string)($first['ticket_name'] ?? '')) !== '' ? trim((string)$first['ticket_name']) : (string)$fill($first['title']);
        $requester = self::ticketRequester($conn, $c);
        if ($requester === null) {
            // Nobody to raise it for: do the work as tasks, so it is not lost.
            self::audit($conn, $caseId, $ctx, 'ticket_no_requester', $name, null);
            $warnings[] = I18n::tFor($ctx->locale, 'starters.written.ticket_no_requester', ['ticket' => $name]);
            $n = 0;
            foreach ($group as $step) if (self::addTaskStep($conn, $ctx, $c, $caseId, $step, $fill, $warnings)) $n++;
            return $n;
        }
        $loc = self::writeLocale($conn, $ctx, $c['owner_analyst_id'] ? (int)$c['owner_analyst_id'] : null);
        $due = null;
        foreach ($group as $step) {
            $d = (new DateTimeImmutable($c['effective_date']))->modify(sprintf('%+d days', $step['due_offset_days']))->format('Y-m-d');
            if ($due === null || $d < $due) $due = $d;
        }
        $kind = JmlKind::tryFrom((string)$c['kind']) ?? JmlKind::Starter;
        $subject = I18n::tFor($loc, 'starters.written.ticket_subject', ['ticket' => $name, 'name' => $c['person_name'], 'date' => self::shownDate($due, $loc)]);

        require_once __DIR__ . '/../entity_links.php';
        $lines = [I18n::tFor($loc, 'starters.written.ticket_intro', [
                     'kind' => I18n::tFor($loc, 'starters.kind.' . $kind->value), 'name' => $c['person_name'], 'date' => self::shownDate((string)$c['effective_date'], $loc)]),
                  I18n::tFor($loc, 'starters.written.ticket_case', ['url' => (defined('BASE_URL') ? BASE_URL : '') . entityLink('jml_case', $caseId)]),
                  ''];
        foreach ($group as $step) {
            $lines[] = '- ' . $fill($step['title']);
            $d = trim((string)$fill($step['description']));
            if ($d !== '') $lines[] = '  ' . str_replace("\n", "\n  ", $d);
        }
        $rows = array_filter($answers, fn($a) => trim((string)$a['value']) !== '');
        if ($rows) {
            $lines[] = '';
            foreach ($rows as $a) $lines[] = $a['label'] . ': ' . $a['value'];
        }

        try {
            $tenantId = $c['tenant_id'] !== null ? (int)$c['tenant_id'] : getDefaultTenantId($conn);
            $in = array_filter([
                'subject'             => mb_substr($subject, 0, 255),
                'description'         => implode("\n", $lines),
                'user_id'             => $requester,
                'assigned_team_id'    => $first['assigned_team_id'],
                'assigned_analyst_id' => $first['assigned_analyst_id'],
                'department_id'       => self::teamDepartment($conn, $first['assigned_team_id']),
                'ticket_type_id'      => !empty($template['ticket_type_id']) ? (int)$template['ticket_type_id'] : null,
            ], fn($v) => $v !== null);
            $ticketId = TicketsService::createTicket($conn, $ctx, $tenantId, $in, null, 'Raised by Starters & leavers case #' . $caseId);
        } catch (Throwable $e) {
            self::audit($conn, $caseId, $ctx, 'step_failed', $name, $e->getMessage());
            $warnings[] = I18n::tFor($ctx->locale, 'starters.written.step_failed', ['step' => $name, 'error' => $e->getMessage()]);
            return 0;
        }
        // The link first: from here on, everything the ticket does knows it belongs to a case
        // (and whether its requester is to be emailed).
        $conn->prepare("INSERT INTO jml_case_tickets (case_id, ticket_id, ticket_name, mute_requester) VALUES (?, ?, ?, ?)")
             ->execute([$caseId, $ticketId, mb_substr($name, 0, 100), empty($template['email_requester']) ? 1 : 0]);
        // Each of the rest is worth having and none is worth losing the ticket over.
        try {
            TicketsService::updateTicket($conn, $ctx, $ticketId, ['work_start_at' => $due . ' 00:00:00', 'work_all_day' => 1], false);
        } catch (Throwable $e) { $warnings[] = $name . ': ' . $e->getMessage(); }
        try {
            ChecklistsService::addTicketChecklist($conn, $ctx, $ticketId, $name, array_map(fn($s) => [
                'title' => (string)$fill($s['title']), 'description' => $fill($s['description']),
            ], $group));
            foreach ($group as $step) {
                if ($step['checklist_template_id']) ChecklistsService::attachTemplateToTicket($conn, $ctx, $ticketId, (int)$step['checklist_template_id'], true);
            }
        } catch (Throwable $e) { $warnings[] = $name . ': ' . $e->getMessage(); }
        $num = $conn->prepare("SELECT ticket_number FROM tickets WHERE id = ?");
        $num->execute([$ticketId]);
        self::audit($conn, $caseId, $ctx, 'ticket_raised', $name, (string)($num->fetchColumn() ?: $ticketId));
        return 1;
    }

    /** A date as the case's language writes it - ISO where intl is not installed. */
    private static function shownDate(string $date, string $locale): string
    {
        $ts = strtotime($date);
        // TRAP: intl is not on every install (slim Docker builds) - an ISO date reads the same in every language.
        $shown = class_exists('IntlDateFormatter')
            ? (string)(new IntlDateFormatter($locale === 'en' ? 'en_GB' : str_replace('-', '_', $locale), IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, date_default_timezone_get()))->format($ts)
            : '';
        return $shown ?: date('Y-m-d', $ts);
    }

    /**
     * The progress columns for a query on jml_cases aliased c: steps_total and steps_done,
     * counting the case's subtasks AND (GH #316) its tickets - a ticket in the trash is not
     * counted; a closed one is done. One definition for the list, the People page and Report
     * Packs, so they can never disagree.
     */
    public static function progressSql(PDO $conn): string
    {
        $tasksTotal = "(SELECT COUNT(*) FROM tasks s WHERE s.parent_task_id = c.parent_task_id)";
        $tasksDone  = "(SELECT COUNT(*) FROM tasks s JOIN task_statuses ss ON ss.id = s.status_id
                         WHERE s.parent_task_id = c.parent_task_id AND ss.is_closed = 1)";
        if (!self::ticketsReady($conn)) return "$tasksTotal AS steps_total, $tasksDone AS steps_done";
        $ticketsTotal = "(SELECT COUNT(*) FROM jml_case_tickets ct JOIN tickets tk ON tk.id = ct.ticket_id
                           WHERE ct.case_id = c.id AND tk.deleted_datetime IS NULL)";
        $ticketsDone  = "(SELECT COUNT(*) FROM jml_case_tickets ct JOIN tickets tk ON tk.id = ct.ticket_id
                           JOIN ticket_statuses ts ON ts.id = tk.status_id
                           WHERE ct.case_id = c.id AND tk.deleted_datetime IS NULL AND ts.is_closed = 1)";
        return "($tasksTotal + $ticketsTotal) AS steps_total, ($tasksDone + $ticketsDone) AS steps_done";
    }

    /** A case's tickets for its page: number, name, team, status, schedule, checklist progress. */
    private static function caseTickets(PDO $conn, int $caseId): array
    {
        if (!self::ticketsReady($conn)) return [];
        $st = $conn->prepare(
            "SELECT tk.id, tk.ticket_number, tk.subject, ct.ticket_name, tk.work_start_datetime AS due_date,
                    tk.deleted_datetime, ts.name AS status_name, COALESCE(ts.is_closed, 0) AS is_closed,
                    tm.name AS team_name, a.full_name AS analyst_name,
                    (SELECT COUNT(*) FROM ticket_checklist_items i JOIN ticket_checklists l ON l.id = i.ticket_checklist_id WHERE l.ticket_id = tk.id) AS items_total,
                    (SELECT COUNT(*) FROM ticket_checklist_items i JOIN ticket_checklists l ON l.id = i.ticket_checklist_id WHERE l.ticket_id = tk.id AND i.is_completed = 1) AS items_done
               FROM jml_case_tickets ct
               JOIN tickets tk ON tk.id = ct.ticket_id
          LEFT JOIN ticket_statuses ts ON ts.id = tk.status_id
          LEFT JOIN teams tm ON tm.id = tk.assigned_team_id
          LEFT JOIN analysts a ON a.id = tk.assigned_analyst_id
              WHERE ct.case_id = ?
           ORDER BY ct.id");
        $st->execute([$caseId]);
        return array_map(function ($r) {
            foreach (['id', 'items_total', 'items_done'] as $k) $r[$k] = (int)$r[$k];
            $r['is_closed'] = (bool)(int)$r['is_closed'];
            $r['in_trash'] = $r['deleted_datetime'] !== null;
            $r['due_date'] = $r['due_date'] ? substr((string)$r['due_date'], 0, 10) : null;
            unset($r['deleted_datetime']);
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Use a template on a case that has none yet (opened without one, or from a
     * form no template matched) - then add its steps.
     */
    public static function useTemplate(PDO $conn, ActorContext $ctx, int $caseId, int $templateId, array &$warnings = []): void
    {
        $c = self::loadForActor($conn, $ctx, $caseId);
        if ($c['template_id']) throw new ServiceError('conflict', 'conflict', 'This case already has a template.');
        $st = $conn->prepare("SELECT id FROM jml_templates WHERE id = ? AND kind = ?");
        $st->execute([$templateId, $c['kind']]);
        if (!$st->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That template is not for this kind of case.');
        $conn->prepare("UPDATE jml_cases SET template_id = ? WHERE id = ?")->execute([$templateId, $caseId]);
        self::audit($conn, $caseId, $ctx, 'template_id', null, (string)$templateId);
        self::applyTemplate($conn, $ctx, $caseId, $warnings);
    }

    // ======================================================================
    //  Answers - from Forms
    // ======================================================================

    /** A submission's answers as label + readable text, in the form's order (the Forms module's own reader). */
    public static function answers(PDO $conn, int $submissionId): array
    {
        require_once __DIR__ . '/../catalogue_approvals.php';
        return catalogueSubmissionAnswers($conn, $submissionId);
    }

    /**
     * The stored answers keyed by lower-cased question label, with each field's
     * type and lookup source - what rules are tested against. By LABEL, not field
     * id: every form version has new field ids, and a rule written against
     * "DMS access?" must still work after somebody edits the form.
     *
     * @return array<string,array{raw:string,type:string,config:mixed}>
     */
    public static function rawAnswers(PDO $conn, int $submissionId): array
    {
        $st = $conn->prepare("SELECT ff.label, ff.field_type, ff.config, d.field_value
                                FROM form_submission_data d JOIN form_fields ff ON ff.id = d.field_id
                               WHERE d.submission_id = ? ORDER BY ff.sort_order, ff.id");
        $st->execute([$submissionId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = mb_strtolower(trim((string)$r['label']));
            if (!isset($out[$k])) $out[$k] = ['raw' => (string)$r['field_value'], 'type' => (string)$r['field_type'], 'config' => $r['config']];
        }
        return $out;
    }

    /**
     * Is a rule met by the answers? NULL / no rules = always. Uses the Forms
     * module's own operator code (formLogicTestRule), so "is", "is not",
     * "contains", "is filled in" mean exactly what they mean on a form; "any of"
     * is "is" for each comma-separated value, and "none of" is its opposite - true
     * when the answer is none of them, a blank answer included (discussion #546).
     *
     * @param mixed $rule  {match: all|any, rules: [{question, op, value}]} as array or JSON
     * @param array $raw  rawAnswers()
     */
    public static function ruleMet($rule, array $raw): bool
    {
        if (is_string($rule)) $rule = json_decode($rule, true);
        if (!is_array($rule) || empty($rule['rules'])) return true;
        require_once __DIR__ . '/../form_logic.php';
        $results = [];
        foreach ($rule['rules'] as $r) {
            $answer = $raw[mb_strtolower(trim((string)($r['question'] ?? '')))]['raw'] ?? '';
            $op = (string)($r['op'] ?? 'equals');
            if ($op === 'any_of' || $op === 'none_of') {
                $hit = false;
                foreach (array_map('trim', explode(',', (string)($r['value'] ?? ''))) as $v) {
                    if ($v !== '' && formLogicTestRule(['field' => 1, 'op' => 'equals', 'value' => $v], [1 => $answer])) { $hit = true; break; }
                }
                $results[] = $op === 'any_of' ? $hit : !$hit;
            } else {
                $results[] = formLogicTestRule(['field' => 1, 'op' => $op, 'value' => (string)($r['value'] ?? '')], [1 => $answer]);
            }
        }
        return ($rule['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : !in_array(false, $results, true);
    }

    /**
     * Fill {Question} in a step's words from the answers (case-insensitive), then
     * {name}, {email}, {job title} and {date} from the case. Each can be worked on
     * on the way in - {First name|initial|upper}, {Last name|lower|nospace} - with
     * the transforms in includes/text_transforms.php (GH #317). An unknown name or
     * transform is left as written, so a typo shows rather than vanishing.
     */
    public static function fillAnswers(string $text, array $answers, array $case): string
    {
        if (!str_contains($text, '{')) return $text;
        require_once __DIR__ . '/../text_transforms.php';
        $map = [];
        foreach ($answers as $a) $map[mb_strtolower(trim((string)$a['label']))] = (string)$a['value'];
        $map += ['name' => (string)$case['person_name'], 'email' => (string)($case['person_email'] ?? ''),
                 'job title' => (string)($case['job_title'] ?? ''), 'date' => date('j M Y', strtotime((string)$case['effective_date']))];
        return textFillPlaceholders($text, $map);
    }

    /**
     * The forms a template can ask - the newest version of each active form -
     * or none while the Forms module is switched off.
     *
     * @return list<array{id:int,name:string}>
     */
    public static function formChoices(PDO $conn): array
    {
        if (!moduleIsEnabled($conn, 'forms')) return [];
        require_once __DIR__ . '/../services/forms.php';
        $out = [];
        foreach (FormsService::formsForPicker($conn) as $f) {
            if ((int)$f['is_active'] === 1) $out[] = ['id' => (int)$f['id'], 'name' => (string)$f['title']];
        }
        return $out;
    }

    /** The first form in a chain of versions - what "the same form" means across versions. */
    public static function formRoot(PDO $conn, int $formId): int
    {
        $q = $conn->prepare("SELECT parent_form_id FROM forms WHERE id = ?");
        for ($hops = 0; $hops < 500; $hops++) {
            $q->execute([$formId]);
            $p = $q->fetchColumn();
            if (!$p) break;
            $formId = (int)$p;
        }
        return $formId;
    }

    /**
     * Which template a form's answers ask for: the active templates of this kind
     * that use this form (any version), in order - the first whose rule the
     * answers meet; failing that, the first with no rule. Null when none fits.
     */
    public static function chooseTemplate(PDO $conn, string $kind, int $submissionId): ?int
    {
        $st = $conn->prepare("SELECT form_id FROM form_submissions WHERE id = ?");
        $st->execute([$submissionId]);
        $formId = (int)$st->fetchColumn();
        if (!$formId) return null;
        $root = self::formRoot($conn, $formId);
        $raw = self::rawAnswers($conn, $submissionId);
        $fallback = null;
        foreach (self::templates($conn, $kind, true) as $t) {
            if (!$t['form_id'] || self::formRoot($conn, (int)$t['form_id']) !== $root) continue;
            if (empty($t['match_rule'])) { $fallback ??= $t['id']; continue; }
            if (self::ruleMet($t['match_rule'], $raw)) return $t['id'];
        }
        return $fallback;
    }

    /**
     * The workflow action "Open a Starters & leavers case" - from a form's own
     * action list (on submit or on approval) or any workflow with a submission.
     * Whatever $a leaves blank is read from the answers: the name from a question
     * called something like "Name", the email from the first email question, the
     * date from the first date question, the job title from "Job title" / "Role".
     * The template is $a['template_id'], else chooseTemplate().
     *
     * @param array $a  kind, template_id?, person_name?, person_email?, effective_date?, job_title?, owner_analyst_id?
     * @param ?int $forTenant  a company's own workflow acts only for that company
     * @return array{case_id:int, template_id:?int, warnings:array}
     */
    public static function openFromSubmission(PDO $conn, array $a, array $payload, ?int $forTenant = null): array
    {
        if (!self::ready($conn)) throw new Exception('Starters & leavers is not set up - run Database Verification.');
        $kind = JmlKind::tryFrom((string)($a['kind'] ?? '')) ?? JmlKind::Starter;
        $submissionId = isset($payload['submission']['id']) ? (int)$payload['submission']['id'] : 0;
        $raw = $submissionId ? self::rawAnswers($conn, $submissionId) : [];
        $answers = $submissionId ? self::answers($conn, $submissionId) : [];
        $text = [];
        foreach ($answers as $x) $text[mb_strtolower(trim((string)$x['label']))] = trim((string)$x['value']);

        $pick = function (callable $test) use ($raw, $text): string {
            foreach ($raw as $label => $f) if ($test($label, $f) && ($text[$label] ?? '') !== '') return $text[$label];
            return '';
        };
        $name  = trim((string)($a['person_name'] ?? '')) ?: $pick(fn($l, $f) => preg_match('/\bname\b/u', $l) && !preg_match('/manager|requester|your name|company|department/u', $l));
        $email = trim((string)($a['person_email'] ?? '')) ?: $pick(fn($l, $f) => $f['type'] === 'email' && !preg_match('/manager|your|requester/u', $l));
        // A date question is a Forms 'datetime' in date mode: the one that sounds
        // like the day ("Start date", "Last day"), else the first.
        $date  = trim((string)($a['effective_date'] ?? ''))
              ?: ($pick(fn($l, $f) => $f['type'] === 'datetime' && preg_match('/start|first|last|leav|move|date|day/u', $l))
              ?: $pick(fn($l, $f) => $f['type'] === 'datetime'));
        $job   = trim((string)($a['job_title'] ?? '')) ?: $pick(fn($l, $f) => (bool)preg_match('/job|role|position/u', $l));
        $date = substr($date, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new Exception('The date was not found in the answers - add a date question, or fill in the action\'s date (for example {{submission.fields.Start date}}).');
        }

        // Who asked decides the company; a mover or leaver is matched by email.
        $tenantId = null;
        if ($submissionId) {
            $s = $conn->prepare("SELECT u.tenant_id FROM form_submissions s JOIN users u ON u.id = s.submitted_by_user_id WHERE s.id = ?");
            $s->execute([$submissionId]);
            $v = $s->fetchColumn();
            if ($v !== false && $v !== null) $tenantId = (int)$v;
        }
        if ($forTenant !== null) {
            if ($tenantId !== null && $tenantId !== $forTenant) throw new Exception('The requester belongs to another company. This workflow only acts for its own company.');
            $tenantId = $forTenant;
        }
        $userId = null;
        if ($kind !== JmlKind::Starter && $email !== '') {
            $u = $conn->prepare("SELECT id FROM users WHERE email = ?" . ($tenantId !== null ? " AND (tenant_id = ? OR tenant_id IS NULL)" : '') . " ORDER BY is_active DESC, id LIMIT 1");
            $u->execute($tenantId !== null ? [$email, $tenantId] : [$email]);
            $userId = ($id = $u->fetchColumn()) ? (int)$id : null;
        }
        $templateId = !empty($a['template_id']) ? (int)$a['template_id'] : ($submissionId ? self::chooseTemplate($conn, $kind->value, $submissionId) : null);

        $ctx = new ActorContext(0, null, 'ui', 'en', 'Workflow');
        $warnings = [];
        $id = self::createCase($conn, $ctx, [
            'kind' => $kind->value, 'effective_date' => $date, 'template_id' => $templateId,
            'user_id' => $userId, 'person_name' => $name ?: ($email ?: 'Not given'), 'person_email' => $email ?: null,
            'job_title' => $job ?: null, 'owner_analyst_id' => !empty($a['owner_analyst_id']) ? (int)$a['owner_analyst_id'] : null,
            'form_submission_id' => $submissionId ?: null, '_from_form' => true, '_tenant_id' => $tenantId,
        ], $warnings);
        if (!$templateId) self::audit($conn, $id, $ctx, 'no_template', null, null);
        return ['case_id' => $id, 'template_id' => $templateId, 'warnings' => $warnings];
    }

    /**
     * Tasks tells us a form on a task was answered (TaskForms::submit). If that
     * task is a case's and the case was waiting for its answers, keep them and
     * add the steps now. A later re-answer only replaces the answers kept.
     */
    public static function taskFormSubmitted(PDO $conn, ActorContext $ctx, int $taskId, int $submissionId): void
    {
        if (!self::ready($conn)) return;
        $st = $conn->prepare("SELECT id, steps_pending FROM jml_cases WHERE parent_task_id = ?");
        $st->execute([$taskId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return;
        $conn->prepare("UPDATE jml_cases SET form_submission_id = ? WHERE id = ?")->execute([$submissionId, (int)$c['id']]);
        if ((int)$c['steps_pending']) {
            $sys = $ctx->actorId > 0 ? $ctx : new ActorContext(0, null, 'ui', 'en', 'Workflow');
            self::applyTemplate($conn, $sys, (int)$c['id']);
        }
    }

    /**
     * The language for text this module WRITES into other modules - the case's task, a
     * custody note. It is saved once and read by everybody, so it follows the case, not
     * the request: the owner's chosen language, else the acting analyst's, else English.
     * A workflow or portal opening (actor 0) has no language of its own.
     */
    private static function writeLocale(PDO $conn, ActorContext $ctx, ?int $ownerId): string
    {
        $ownerId = $ownerId ?: ($ctx->actorId > 0 ? $ctx->actorId : null);
        if ($ownerId) {
            $st = $conn->prepare("SELECT preference_value FROM user_preferences WHERE analyst_id = ? AND preference_key = 'interface_language' LIMIT 1");
            $st->execute([$ownerId]);
            if ($v = $st->fetchColumn()) return (string)$v;
        }
        return $ctx->actorId > 0 ? $ctx->locale : I18n::DEFAULT_LOCALE;
    }

    /**
     * Rewrites a case's parent task title and description from the case as it stands -
     * kind, name, date, answers - exactly as opening it would have written them. The demo
     * import uses it (includes/demo_data.php): demo tasks are inserted as plain rows, so
     * their titles cannot carry a date relative to the day of the import.
     */
    public static function refreshTaskText(PDO $conn, int $caseId): void
    {
        $st = $conn->prepare("SELECT kind, person_name, effective_date, parent_task_id, form_submission_id, owner_analyst_id FROM jml_cases WHERE id = ?");
        $st->execute([$caseId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        $kind = $c ? JmlKind::tryFrom((string)$c['kind']) : null;
        if (!$kind || !$c['parent_task_id']) return;
        $loc = self::writeLocale($conn, new ActorContext(0, null, 'ui', 'en', 'Workflow'), $c['owner_analyst_id'] ? (int)$c['owner_analyst_id'] : null);
        $answers = $c['form_submission_id'] ? self::answers($conn, (int)$c['form_submission_id']) : [];
        $conn->prepare("UPDATE tasks SET title = ?, description = ? WHERE id = ?")->execute([
            self::taskTitle($kind, (string)$c['person_name'], (string)$c['effective_date'], $loc),
            self::taskDescription($caseId, $answers, $loc),
            (int)$c['parent_task_id'],
        ]);
        require_once __DIR__ . '/../search/records.php';   // Global Search: the task's words just changed
        searchIndexRecordSafe($conn, SEARCH_SOURCE_TASK, (int)$c['parent_task_id']);
    }

    /** The task title a case's work is filed under - "Leaver: Jane Smith (31 Oct 2026)", in the case's language. */
    private static function taskTitle(JmlKind $kind, string $name, string $date, string $locale): string
    {
        $ts = strtotime($date);
        // TRAP: intl is not on every install (slim Docker builds) - an ISO date reads the same in every language.
        $shown = class_exists('IntlDateFormatter')
            ? (string)(new IntlDateFormatter($locale === 'en' ? 'en_GB' : str_replace('-', '_', $locale), IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, date_default_timezone_get()))->format($ts)
            : date('Y-m-d', $ts);
        $title = I18n::tFor($locale, 'starters.written.task_title', [
            'kind' => I18n::tFor($locale, 'starters.kind.' . $kind->value), 'name' => $name, 'date' => $shown ?: date('Y-m-d', $ts),
        ]);
        return mb_substr($title, 0, 255);
    }

    /** The parent task's description - a way back to the case. */
    private static function taskDescription(int $caseId, array $answers, string $locale): string
    {
        require_once __DIR__ . '/../entity_links.php';
        $url = (defined('BASE_URL') ? BASE_URL : '') . entityLink('jml_case', $caseId);
        $h = '<p>' . htmlspecialchars(I18n::tFor($locale, 'starters.written.task_intro')) . '</p>'
           . '<p><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars(I18n::tFor($locale, 'starters.written.task_open')) . '</a></p>';
        // The answers, where the work is done - so nobody goes looking for the form.
        $rows = array_filter($answers, fn($a) => trim((string)$a['value']) !== '');
        if ($rows) {
            $h .= '<table>';
            foreach ($rows as $a) $h .= '<tr><td><strong>' . htmlspecialchars((string)$a['label']) . '</strong></td><td>' . nl2br(htmlspecialchars((string)$a['value'])) . '</td></tr>';
            $h .= '</table>';
        }
        return $h;
    }

    /**
     * One case for its page: the case, the person, its steps (read from Tasks),
     * progress, and - for a mover or leaver - the kit they hold (from Assets).
     */
    public static function getCase(PDO $conn, ActorContext $ctx, int $id): array
    {
        $c = self::loadForActor($conn, $ctx, $id);
        $c['steps'] = self::caseSteps($conn, $c['parent_task_id'] ? (int)$c['parent_task_id'] : 0);
        $c['tickets'] = self::caseTickets($conn, $id);   // GH #316
        $c['progress'] = self::progressOf(array_merge($c['steps'], array_filter($c['tickets'], fn($t) => !$t['in_trash'])));
        $c['person'] = null;
        $c['kit'] = [];
        if ($c['user_id']) {
            $st = $conn->prepare("SELECT id, display_name, email, job_title, department, is_active, " . userManagedSql('users') . " AS is_managed, deactivated_datetime FROM users WHERE id = ?");
            $st->execute([(int)$c['user_id']]);
            if ($p = $st->fetch(PDO::FETCH_ASSOC)) {
                $p['is_active'] = (bool)(int)$p['is_active'];
                $p['is_managed'] = (bool)(int)($p['is_managed'] ?? 0);
                $c['person'] = $p;
            }
            // The kit, as Assets knows it - null when the analyst may not see Assets.
            if (analystCanAccessModule($conn, $ctx->actorId, 'assets')) {
                $held = AssetsService::assetsForUser($conn, $ctx, (int)$c['user_id']);
                $c['kit'] = $held['assets'] ?? [];
            }
        }
        // The answers (Forms) and, while the steps wait for them, where to give them.
        $c['answers'] = $c['form_submission_id'] ? self::answers($conn, (int)$c['form_submission_id']) : [];
        $c['steps_pending'] = (bool)(int)($c['steps_pending'] ?? 0);
        $c['form_title'] = null;
        $c['task_forms_on'] = true;
        if ($c['template_id']) {
            $f = $conn->prepare("SELECT f.title FROM jml_templates t JOIN forms f ON f.id = t.form_id WHERE t.id = ?");
            $f->execute([$c['template_id']]);
            $c['form_title'] = $f->fetchColumn() ?: null;
            if ($c['steps_pending']) {
                require_once __DIR__ . '/../services/task_forms.php';
                $c['task_forms_on'] = TaskForms::enabled($conn);
            }
        }
        $h = $conn->prepare("SELECT a.*, an.full_name AS analyst_name FROM jml_audit a LEFT JOIN analysts an ON an.id = a.analyst_id WHERE a.case_id = ? ORDER BY a.created_datetime DESC, a.id DESC");
        $h->execute([$id]);
        $c['history'] = $h->fetchAll(PDO::FETCH_ASSOC);
        return $c;
    }

    /** The case's steps: the subtasks of its parent task, as Tasks holds them. */
    private static function caseSteps(PDO $conn, int $parentTaskId): array
    {
        if ($parentTaskId <= 0) return [];
        $st = $conn->prepare(
            "SELECT t.id, t.title, t.start_date, t.due_date, t.completed_datetime, ts.name AS status_name, ts.colour AS status_colour,
                    COALESCE(ts.is_closed, 0) AS is_closed, a.full_name AS analyst_name, tm.name AS team_name
               FROM tasks t
          LEFT JOIN task_statuses ts ON ts.id = t.status_id
          LEFT JOIN analysts a ON a.id = t.assigned_analyst_id
          LEFT JOIN teams tm ON tm.id = t.assigned_team_id
              WHERE t.parent_task_id = ?
           ORDER BY t.due_date IS NULL, t.due_date, t.id"
        );
        $st->execute([$parentTaskId]);
        return array_map(function ($r) { $r['id'] = (int)$r['id']; $r['is_closed'] = (bool)(int)$r['is_closed']; return $r; }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Done and total, from the steps. */
    private static function progressOf(array $steps): array
    {
        $done = count(array_filter($steps, fn($s) => $s['is_closed']));
        return ['done' => $done, 'total' => count($steps)];
    }

    /**
     * The register: cases this analyst may see, newest date first, with progress
     * counted from Tasks in the same query.
     *
     * @param array $f  kind?, status? (open | done | cancelled | '' = all)
     */
    public static function listCases(PDO $conn, int $analystId, array $f = []): array
    {
        // The screen: the ACTIVE company (the header's picker), as before.
        [$tSql, $tArgs] = activeTenantFilter($conn, $analystId, 'c');
        return self::casesQuery($conn, $tSql, $tArgs, $f, 1000);
    }

    /**
     * Cases for a READER - ['analyst_id' => int, 'company_scope' => ?int[]] - across every
     * company they may see, narrowed by company_scope, never widened (readerCompanySql()).
     * For the AI doors (MCP expansion Wave 1), which have no session and so no active company.
     *
     * @param array $f  kind, status (default open), within_days (effective date by then,
     *                  overdue included), q (person's name or email)
     */
    public static function listCasesFor(PDO $conn, array $reader, array $f = []): array
    {
        [$tSql, $tArgs] = readerCompanySql($conn, $reader, 'c.tenant_id');
        return self::casesQuery($conn, $tSql, $tArgs, $f + ['status' => 'open'], 200);
    }

    /** May this reader see this case? (company only - the same rule as the list). */
    public static function canReadCase(PDO $conn, array $reader, int $id): bool
    {
        [$tSql, $tArgs] = readerCompanySql($conn, $reader, 'c.tenant_id');
        $st = $conn->prepare("SELECT 1 FROM jml_cases c WHERE c.id = ? $tSql");
        $st->execute(array_merge([$id], $tArgs));
        return (bool)$st->fetchColumn();
    }

    /** The one case list query behind listCases() and listCasesFor(); $tSql is the company rule. */
    private static function casesQuery(PDO $conn, string $tSql, array $tArgs, array $f, int $limit): array
    {
        $where = ['1=1']; $args = [];
        if (!empty($f['kind']) && JmlKind::tryFrom($f['kind'])) { $where[] = 'c.kind = ?'; $args[] = $f['kind']; }
        if (!empty($f['status']) && JmlStatus::tryFrom($f['status'])) { $where[] = 'c.status = ?'; $args[] = $f['status']; }
        if (isset($f['within_days'])) {
            $where[] = 'c.effective_date IS NOT NULL AND c.effective_date <= ?';
            $args[] = gmdate('Y-m-d', strtotime('+' . max(0, min(366, (int)$f['within_days'])) . ' days'));
        }
        if (trim((string)($f['q'] ?? '')) !== '') {
            $where[] = '(c.person_name LIKE ? OR c.person_email LIKE ?)';
            $like = '%' . trim((string)$f['q']) . '%';
            array_push($args, $like, $like);
        }
        $st = $conn->prepare(
            "SELECT c.id, c.kind, c.person_name, c.person_email, c.user_id, c.effective_date, c.status, c.tenant_id, c.steps_pending,
                    tn.name AS company_name, tp.name AS template_name, own.full_name AS owner_name,
                    " . self::progressSql($conn) . "
               FROM jml_cases c
          LEFT JOIN tenants tn ON tn.id = c.tenant_id
          LEFT JOIN jml_templates tp ON tp.id = c.template_id
          LEFT JOIN analysts own ON own.id = c.owner_analyst_id
              WHERE " . implode(' AND ', $where) . $tSql . "
           ORDER BY c.status = 'open' DESC, c.effective_date ASC, c.id DESC
              LIMIT " . (int)$limit
        );
        $st->execute(array_merge($args, $tArgs));
        return array_map(function ($r) {
            foreach (['id', 'user_id', 'tenant_id', 'steps_total', 'steps_done'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Close a case as done, cancel it, or reopen it. Done fires
     * jml.case_completed. Neither done nor cancelled touches the tasks: a step
     * still open is somebody's work, and closing it silently would hide that.
     */
    public static function setStatus(PDO $conn, ActorContext $ctx, int $id, string $status): void
    {
        $to = JmlStatus::tryFrom($status);
        if (!$to) throw new ServiceError('validation', 'invalid_field', 'Unknown status.');
        $c = self::loadForActor($conn, $ctx, $id);
        if ($c['status'] === $to->value) return;
        $conn->prepare("UPDATE jml_cases SET status = ?, completed_datetime = " . ($to === JmlStatus::Done ? 'UTC_TIMESTAMP()' : 'NULL') . " WHERE id = ?")
             ->execute([$to->value, $id]);
        self::audit($conn, $id, $ctx, 'status', $c['status'], $to->value);
        if ($to === JmlStatus::Done) {
            WorkflowEngine::dispatch('jml.case_completed', ['jml_case' => self::eventPayload($conn, $id)]);
        }
    }

    // ----------------------------------------------------------------------
    //  Discussion #548: when every step of a case is finished
    // ----------------------------------------------------------------------

    /** True once Database Verification has added jml_templates.auto_done and jml_cases.steps_finished_datetime. */
    public static function finishedReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $conn->query("SELECT auto_done FROM jml_templates LIMIT 0");
            $conn->query("SELECT steps_finished_datetime FROM jml_cases LIMIT 0");
            return $ready = true;
        } catch (Throwable $e) {
            return $ready = false;
        }
    }

    /**
     * Look at one open case: when its last step has just been finished, say so ONCE -
     * a history line and the jml.steps_finished workflow trigger - and, when its template
     * says "Mark the case done when every step is finished", mark it done (which fires
     * jml.case_completed, exactly as pressing Done does). A case whose steps were all
     * finished and then one reopened is unflagged, so it can finish - and say so - again.
     *
     * A case with no steps never finishes this way: there is nothing to have done.
     *
     * TRAP: steps_finished_datetime is claimed with "... WHERE steps_finished_datetime IS
     * NULL" and rowCount(), not read-then-write: a ticket closed on the screen and the
     * background job can look at the same case at the same moment, and the trigger must
     * fire once.
     *
     * @return array{finished:bool, done:bool}  whether it fired now, whether it was marked done now
     */
    public static function checkFinished(PDO $conn, int $caseId): array
    {
        $out = ['finished' => false, 'done' => false];
        if (!self::finishedReady($conn)) return $out;
        $st = $conn->prepare("SELECT c.id, c.status, c.steps_finished_datetime, COALESCE(tp.auto_done, 0) AS auto_done, " . self::progressSql($conn) . "
                                FROM jml_cases c LEFT JOIN jml_templates tp ON tp.id = c.template_id WHERE c.id = ?");
        $st->execute([$caseId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c || $c['status'] !== JmlStatus::Open->value) return $out;
        $total = (int)$c['steps_total'];
        $done  = (int)$c['steps_done'];
        if ($total === 0 || $done < $total) {
            if ($c['steps_finished_datetime'] !== null) {
                $conn->prepare("UPDATE jml_cases SET steps_finished_datetime = NULL WHERE id = ?")->execute([$caseId]);
            }
            return $out;
        }
        $system = ActorContext::system('Starters & leavers');
        if ($c['steps_finished_datetime'] === null) {
            $claim = $conn->prepare("UPDATE jml_cases SET steps_finished_datetime = UTC_TIMESTAMP() WHERE id = ? AND steps_finished_datetime IS NULL");
            $claim->execute([$caseId]);
            if ($claim->rowCount() === 1) {
                self::audit($conn, $caseId, $system, 'steps_finished', null, (string)$total);
                WorkflowEngine::dispatch('jml.steps_finished', ['jml_case' => self::eventPayload($conn, $caseId)]);
                $out['finished'] = true;
            }
        }
        if ((int)$c['auto_done'] === 1) {
            self::setStatus($conn, $system, $caseId, JmlStatus::Done->value);
            $out['done'] = true;
        }
        return $out;
    }

    /**
     * Called by WorkflowEngine::dispatch() for every ticket.status_changed, task.status_changed
     * and task.completed, so a case finishes the moment its last step closes - however it was
     * closed, as long as something fired the event. The background job (cron/starters_finished.php,
     * sweepFinished) catches the ways that fire none: a merge, an import, a status renamed closed.
     */
    public static function stepEvent(PDO $conn, string $event, array $payload): void
    {
        if (!self::finishedReady($conn)) return;
        $cases = [];
        if ($event === 'ticket.status_changed' && !empty($payload['ticket']['id']) && self::ticketsReady($conn)) {
            $st = $conn->prepare("SELECT case_id FROM jml_case_tickets WHERE ticket_id = ?");
            $st->execute([(int)$payload['ticket']['id']]);
            $cases = $st->fetchAll(PDO::FETCH_COLUMN);
        } elseif (($event === 'task.status_changed' || $event === 'task.completed') && !empty($payload['task']['id'])) {
            $st = $conn->prepare("SELECT c.id FROM jml_cases c JOIN tasks t ON t.parent_task_id = c.parent_task_id WHERE t.id = ?");
            $st->execute([(int)$payload['task']['id']]);
            $cases = $st->fetchAll(PDO::FETCH_COLUMN);
        }
        foreach ($cases as $id) self::checkFinished($conn, (int)$id);
    }

    /**
     * The background job's pass: every open case whose steps are all finished and that has
     * not said so yet (or whose template marks it done), and every flagged case a step has
     * since reopened.
     *
     * @return array{checked:int, finished:int, done:int}
     */
    public static function sweepFinished(PDO $conn, int $max = 500): array
    {
        $out = ['checked' => 0, 'finished' => 0, 'done' => 0];
        if (!self::finishedReady($conn)) return $out;
        $ids = $conn->query("SELECT x.id FROM (
                                SELECT c.id, c.steps_finished_datetime, COALESCE(tp.auto_done, 0) AS auto_done, " . self::progressSql($conn) . "
                                  FROM jml_cases c LEFT JOIN jml_templates tp ON tp.id = c.template_id
                                 WHERE c.status = 'open') x
                              WHERE (x.steps_total > 0 AND x.steps_done = x.steps_total AND (x.steps_finished_datetime IS NULL OR x.auto_done = 1))
                                 OR (x.steps_finished_datetime IS NOT NULL AND x.steps_done < x.steps_total)
                              ORDER BY x.id LIMIT " . max(1, (int)$max))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $r = self::checkFinished($conn, (int)$id);
            $out['checked']++;
            if ($r['finished']) $out['finished']++;
            if ($r['done']) $out['done']++;
        }
        return $out;
    }

    /**
     * GH #588: change a case's details after it was opened - a start date that slips, a
     * notice period cut short, a name typed wrong. Only the fields sent change; each
     * change is a line in the case's history (old and new value).
     *
     * When the date moves and $in['move_steps'] is true (the Edit dialog's tick, on by
     * default), every step still open moves with it, keeping the gap it had from the old
     * date: a task step's start and due date, a ticket step's start (#316). A step that is
     * done is left where it was - it happened when it happened. The case's own task is
     * always due on the case's date, and its title (name and date) is rewritten.
     *
     * The name and email belong to Users once the case is linked to somebody there, so
     * they can only be changed while it is not.
     *
     * @param array $in  any of person_name, person_email, job_title, effective_date (Y-m-d),
     *                   owner_analyst_id (null for nobody), notes; move_steps (bool)
     * @return array{moved:int}  how many steps moved
     */
    public static function updateCase(PDO $conn, ActorContext $ctx, int $id, array $in): array
    {
        $c = self::loadForActor($conn, $ctx, $id);
        $set = [];
        $text = function (string $key, int $max) use ($in, $c, &$set) {
            if (!array_key_exists($key, $in)) return;
            $v = trim((string)$in[$key]);
            $v = $v === '' ? null : mb_substr($v, 0, $max);
            if ($v !== ($c[$key] ?? null)) $set[$key] = $v;
        };
        if ($c['user_id'] === null) {
            $text('person_name', 255);
            $text('person_email', 255);
            if (array_key_exists('person_name', $set) && $set['person_name'] === null) {
                throw new ServiceError('validation', 'missing_field', 'Give the person\'s name.');
            }
            if (!empty($set['person_email']) && !filter_var($set['person_email'], FILTER_VALIDATE_EMAIL)) {
                throw new ServiceError('validation', 'invalid_field', 'That email address does not look right.');
            }
        }
        $text('job_title', 150);
        $text('notes', 5000);

        $oldDate = (string)$c['effective_date'];
        $newDate = $oldDate;
        if (array_key_exists('effective_date', $in)) {
            $d = (string)$in['effective_date'];
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d)) {
                throw new ServiceError('validation', 'invalid_field', 'Choose the date - the first day, the move, or the last day.');
            }
            if ($d !== $oldDate) { $set['effective_date'] = $d; $newDate = $d; }
        }

        if ($set) {
            $cols = implode(', ', array_map(fn($k) => "$k = ?", array_keys($set)));
            $conn->prepare("UPDATE jml_cases SET $cols WHERE id = ?")->execute(array_merge(array_values($set), [$id]));
            foreach ($set as $k => $v) self::audit($conn, $id, $ctx, $k, $c[$k] !== null ? (string)$c[$k] : null, $v);
        }
        if (array_key_exists('owner_analyst_id', $in)) {
            $owner = $in['owner_analyst_id'] !== null && $in['owner_analyst_id'] !== '' ? (int)$in['owner_analyst_id'] : null;
            self::setOwner($conn, $ctx, $id, $owner);
        }

        $moved = 0;
        if ($newDate !== $oldDate && $c['parent_task_id']) {
            // The case's own task is due on the case's date, whatever the tick says.
            TasksService::saveTask($conn, $ctx, ['id' => (int)$c['parent_task_id'], 'due_date' => $newDate]);
            if (!array_key_exists('move_steps', $in) || !empty($in['move_steps'])) {
                $days = (int)round((strtotime($newDate) - strtotime($oldDate)) / 86400);
                $shift = fn(?string $d) => $d ? (new DateTimeImmutable(substr($d, 0, 10)))->modify(sprintf('%+d days', $days))->format('Y-m-d') : null;
                foreach (self::caseSteps($conn, (int)$c['parent_task_id']) as $s) {
                    if ($s['is_closed'] || (!$s['due_date'] && empty($s['start_date']))) continue;
                    $patch = ['id' => (int)$s['id']];
                    if ($s['due_date']) $patch['due_date'] = $shift($s['due_date']);
                    if (!empty($s['start_date'])) $patch['start_date'] = $shift($s['start_date']);
                    TasksService::saveTask($conn, $ctx, $patch);
                    $moved++;
                }
                require_once __DIR__ . '/../services/tickets.php';
                foreach (self::caseTickets($conn, $id) as $t) {
                    if ($t['is_closed'] || $t['in_trash'] || !$t['due_date']) continue;
                    TicketsService::updateTicket($conn, $ctx, (int)$t['id'], ['work_start_at' => $shift($t['due_date']) . ' 00:00:00', 'work_all_day' => 1], true);
                    $moved++;
                }
                if ($moved) self::audit($conn, $id, $ctx, 'steps_moved', null, (string)$moved);
            }
        }
        if (array_key_exists('person_name', $set) || $newDate !== $oldDate) self::refreshTaskText($conn, $id);
        return ['moved' => $moved];
    }

    /**
     * A starter added to Users after the case was opened: link the case to them,
     * so their kit and their People page join up.
     */
    public static function linkUser(PDO $conn, ActorContext $ctx, int $id, int $userId): void
    {
        $c = self::loadForActor($conn, $ctx, $id);
        if ($ctx->actorId > 0 && !analystCanAccessUser($conn, $ctx->actorId, $userId)) {
            throw new ServiceError('not_found', 'not_found', 'Person not found.');
        }
        $conn->prepare("UPDATE jml_cases SET user_id = ? WHERE id = ?")->execute([$userId, $id]);
        self::audit($conn, $id, $ctx, 'user_id', $c['user_id'], (string)$userId);
    }

    /**
     * Hand a case to another owner - the analyst-leaving tool's reassignment
     * (includes/analyst_lifecycle.php) moves open cases through here.
     *
     * @param ?int $toId  the new owner; null for nobody
     */
    public static function setOwner(PDO $conn, ActorContext $ctx, int $id, ?int $toId): void
    {
        $c = self::loadForActor($conn, $ctx, $id);
        if ($c['owner_analyst_id'] === $toId) return;
        $conn->prepare("UPDATE jml_cases SET owner_analyst_id = ? WHERE id = ?")->execute([$toId, $id]);
        self::audit($conn, $id, $ctx, 'owner_analyst_id', $c['owner_analyst_id'] !== null ? (string)$c['owner_analyst_id'] : null, $toId !== null ? (string)$toId : null);
    }

    // ======================================================================
    //  Kit and the account - through Assets and Users
    // ======================================================================

    /**
     * Give a starter (or mover) a piece of kit: Assets custody, with its history,
     * its event and its handover document - nothing re-implemented here.
     */
    public static function issueKit(PDO $conn, ActorContext $ctx, int $caseId, int $assetId): void
    {
        $c = self::loadForActor($conn, $ctx, $caseId);
        if (!$c['user_id']) throw new ServiceError('validation', 'invalid_field', 'Link this case to the person in Users first.');
        self::assertAsset($conn, $ctx, $assetId);
        AssetsService::assignUser($conn, $ctx, $assetId, ['user_id' => (int)$c['user_id'], 'notes' => I18n::tFor(self::writeLocale($conn, $ctx, $c['owner_analyst_id'] ? (int)$c['owner_analyst_id'] : null), 'starters.written.kit_note', ['id' => $caseId])]);
        self::audit($conn, $caseId, $ctx, 'kit_issued', null, (string)$assetId);
    }

    /**
     * Take back a piece of kit from a leaver (or mover): Assets custody, then -
     * if a status is chosen - the asset's status through AssetsService, so a
     * status ticked Retired retires it, with the date, as anywhere else.
     *
     * @param ?int $statusId  the asset status to set after it is back (e.g. In stock, Retired)
     */
    public static function recoverKit(PDO $conn, ActorContext $ctx, int $caseId, int $assetId, ?int $statusId = null): void
    {
        $c = self::loadForActor($conn, $ctx, $caseId);
        if (!$c['user_id']) throw new ServiceError('validation', 'invalid_field', 'This case is not linked to a person.');
        self::assertAsset($conn, $ctx, $assetId);
        AssetsService::unassignUser($conn, $ctx, $assetId, (int)$c['user_id']);
        if ($statusId) {
            AssetsService::updateFields($conn, $ctx, $assetId, ['asset_status_id' => $statusId]);
        }
        self::audit($conn, $caseId, $ctx, 'kit_recovered', (string)$assetId, $statusId ? 'status ' . $statusId : null);
    }

    /**
     * Mark a leaver as left in Users - the same change the person screen makes
     * (userActiveSets). Refused for a person kept up to date from a directory:
     * the next sync would switch them back on, so it must be done there.
     */
    public static function markLeft(PDO $conn, ActorContext $ctx, int $caseId): void
    {
        $c = self::loadForActor($conn, $ctx, $caseId);
        if ($c['kind'] !== JmlKind::Leaver->value || !$c['user_id']) {
            throw new ServiceError('validation', 'invalid_field', 'Only a leaver linked to a person can be marked as left.');
        }
        $st = $conn->prepare("SELECT is_active, " . userManagedSql('users') . " AS is_managed FROM users WHERE id = ?");
        $st->execute([(int)$c['user_id']]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) throw new ServiceError('not_found', 'not_found', 'Person not found.');
        if (!empty($u['is_managed'])) {
            throw new ServiceError('validation', 'invalid_field', 'This person is kept up to date from a directory. Disable the account there; the next sync marks them as left here.');
        }
        if (!(int)$u['is_active']) return;
        $conn->prepare("UPDATE users SET " . implode(', ', userActiveSets(false)) . " WHERE id = ?")->execute([(int)$c['user_id']]);
        self::audit($conn, $caseId, $ctx, 'person_left', null, (string)$c['user_id']);
    }

    /** The asset exists and the analyst may work on it (the custody service does not check scope itself). */
    private static function assertAsset(PDO $conn, ActorContext $ctx, int $assetId): void
    {
        if ($ctx->actorId > 0 && !analystCanAccessAsset($conn, $ctx->actorId, $assetId)) {
            throw new ServiceError('not_found', 'not_found', 'Asset not found.');
        }
    }

    // ======================================================================
    //  For other modules
    // ======================================================================

    /**
     * A person's cases, newest first - the section on their People page.
     *
     * @param int $analystId  the reader - only cases in their company scope
     * @return list<array{id:int,kind:string,effective_date:string,status:string,template:?string,steps_done:int,steps_total:int,url:string}>
     */
    public static function casesForPerson(PDO $conn, int $analystId, int $userId): array
    {
        if (!self::ready($conn)) return [];
        require_once __DIR__ . '/../entity_links.php';
        [$tSql, $tArgs] = activeTenantFilter($conn, $analystId, 'c');
        $st = $conn->prepare(
            "SELECT c.id, c.kind, c.effective_date, c.status, tp.name AS template,
                    " . self::progressSql($conn) . "   -- GH #316: tickets count too
               FROM jml_cases c
          LEFT JOIN jml_templates tp ON tp.id = c.template_id
              WHERE c.user_id = ?" . $tSql . "
           ORDER BY c.effective_date DESC, c.id DESC LIMIT 50"
        );
        $st->execute(array_merge([$userId], $tArgs));
        return array_map(fn($r) => ['id' => (int)$r['id'], 'kind' => $r['kind'], 'effective_date' => $r['effective_date'],
                                     'status' => $r['status'], 'template' => $r['template'],
                                     'steps_done' => (int)$r['steps_done'], 'steps_total' => (int)$r['steps_total'],
                                     'url' => entityLink('jml_case', (int)$r['id'])],
                         $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** What a workflow sees about a case (jml.case_created / jml.case_completed). */
    public static function eventPayload(PDO $conn, int $id): array
    {
        $st = $conn->prepare("SELECT c.*, tp.name AS template_name FROM jml_cases c LEFT JOIN jml_templates tp ON tp.id = c.template_id WHERE c.id = ?");
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'id'             => (int)($c['id'] ?? $id),
            'kind'           => $c['kind'] ?? null,
            'person_name'    => $c['person_name'] ?? null,
            'person_email'   => $c['person_email'] ?? null,
            'user_id'        => isset($c['user_id']) ? (int)$c['user_id'] : null,
            'effective_date' => $c['effective_date'] ?? null,
            'status'         => $c['status'] ?? null,
            'template_name'  => $c['template_name'] ?? null,
            'parent_task_id' => isset($c['parent_task_id']) ? (int)$c['parent_task_id'] : null,
            'tenant_id'      => isset($c['tenant_id']) ? (int)$c['tenant_id'] : null,
        ];
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /** The case row, if this analyst's company scope reaches it; 404 otherwise. */
    public static function loadForActor(PDO $conn, ActorContext $ctx, int $id): array
    {
        $st = $conn->prepare("SELECT c.*, tp.name AS template_name, tn.name AS company_name, own.full_name AS owner_name
                                FROM jml_cases c
                           LEFT JOIN jml_templates tp ON tp.id = c.template_id
                           LEFT JOIN tenants tn ON tn.id = c.tenant_id
                           LEFT JOIN analysts own ON own.id = c.owner_analyst_id
                               WHERE c.id = ?");
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) throw new ServiceError('not_found', 'not_found', 'Case not found.');
        if ($ctx->actorId > 0) {
            [$tSql, $tArgs] = activeTenantFilter($conn, $ctx->actorId, 'c');
            if ($tSql !== '') {
                $chk = $conn->prepare("SELECT 1 FROM jml_cases c WHERE c.id = ?" . $tSql);
                $chk->execute(array_merge([$id], $tArgs));
                if (!$chk->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Case not found.');
            }
        }
        foreach (['id', 'tenant_id', 'user_id', 'manager_user_id', 'template_id', 'parent_task_id', 'owner_analyst_id', 'created_by', 'form_submission_id'] as $k) {
            $c[$k] = ($c[$k] ?? null) === null ? null : (int)$c[$k];
        }
        return $c;
    }

    /** One line of a case's history. */
    private static function audit(PDO $conn, int $caseId, ActorContext $ctx, string $field, ?string $old, ?string $new): void
    {
        $conn->prepare("INSERT INTO jml_audit (case_id, analyst_id, field_name, old_value, new_value) VALUES (?, ?, ?, ?, ?)")
             ->execute([$caseId, $ctx->actorId > 0 ? $ctx->actorId : null, $field,
                        $old !== null ? mb_substr($old, 0, 1000) : null, $new !== null ? mb_substr($new, 0, 1000) : null]);
    }
}
