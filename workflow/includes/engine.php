<?php
/**
 * Workflow Engine
 * ----------------------------------------------------------------------
 *
 * Cross-module automation. Other modules CALL into this engine when their
 * events happen (e.g. tickets/save.php calls WorkflowEngine::dispatch(
 * 'ticket.created', ['ticket' => $row]) after a successful insert). The
 * engine finds active workflows matching the event, evaluates conditions
 * against the payload, executes actions in order, and writes a row to
 * workflow_executions for every run so the user can see what happened.
 *
 * The contract is deliberately small in v1:
 *
 *   - Triggers are flat event-name strings. The catalogue lives in
 *     availableTriggers(); new ones are added here and wired in their
 *     module's save flow.
 *
 *   - Conditions are an array of {field, op, value} objects. The engine
 *     reads `field` from the payload via dot-notation (`ticket.priority`).
 *     All conditions must match (AND). If empty, the workflow always fires.
 *
 *   - Actions are an array of {type, args} objects executed in order.
 *     The catalogue lives in availableActions(); the handlers live as
 *     private methods on this class so each action's contract is in one
 *     place.
 *
 *   - Actions run synchronously, in the request that raised the event - keep
 *     them fast and idempotent. The exception is send_webhook, which only
 *     queues: cron/webhook_deliveries.php sends with retries.
 *
 *   - Companies (GH #209): a workflow is shared (tenant_id NULL, runs for
 *     every company) or one company's own (runs for that company's events,
 *     and its actions may only touch that company's records). See
 *     includes/workflow_tenancy.php and the "Company boundary" section below.
 *
 * Failures don't propagate. The engine catches per-step exceptions, logs
 * them in the execution row, and continues. The point is that a buggy
 * workflow can't take down the host module's request.
 *
 * @wiki Workflows
 */
require_once __DIR__ . '/../../includes/workflow_tenancy.php';

class WorkflowEngine
{
    // -----------------------------------------------------------------
    //  Infinite-loop protection (request-scoped)
    // -----------------------------------------------------------------
    //
    // Workflow actions mutate host data, and host modules dispatch events
    // from their save flows — so a workflow can trigger itself, either
    // directly (A fires an event that re-runs A) or through a cycle
    // (A -> B -> A). Execution is synchronous within one PHP request, so we
    // guard with three request-scoped counters reset naturally per request:
    //
    //   1. $activeWorkflowIds — the stack of workflow ids currently running.
    //      A workflow already on the stack is refused re-entry. This alone
    //      catches every cycle: a cycle must revisit a node still on the
    //      stack.
    //   2. MAX_CHAIN_DEPTH — a hard ceiling on nesting depth. Backstop for an
    //      absurdly deep but acyclic cascade (A -> B -> C -> ... all distinct).
    //   3. MAX_RUNS_PER_REQUEST — a ceiling on total runs in one request.
    //      Backstop for fan-out blow-ups where each run spawns new, distinct
    //      workflows without ever cycling.
    //
    // A blocked run is still recorded as an 'aborted' execution row so the
    // user can see the engine stepped in (see recordAbortedRun()).

    private const MAX_CHAIN_DEPTH       = 10;

    /**
     * GH #364: branching. Two entry types that live in the same actions list as ordinary
     * actions but are NOT in the action catalogue (so they never appear in the action-type
     * dropdown, the REST API's /workflow-actions or the AI's list):
     *   branch_if     - If / Else if / Otherwise. args: branches[] {label, match all|any,
     *                   conditions[], actions[]}, otherwise {actions[]}
     *   branch_switch - Choose by value. args: field, compare equals|contains,
     *                   cases[] {label, values[], actions[]}, default {actions[]}
     * The first branch / case that matches runs; nothing matching runs Otherwise / Default,
     * which is ALWAYS there (normaliseActionTree() adds an empty one) so an unexpected or
     * missing value always lands somewhere and the run says so.
     */
    public const BRANCH_TYPES = ['branch_if', 'branch_switch'];
    /** A branch inside a branch inside a branch, and no deeper - past that it is two workflows. */
    public const MAX_BRANCH_DEPTH = 3;
    private const MAX_RUNS_PER_REQUEST  = 100;

    private static $chainDepth       = 0;
    private static $runsThisRequest  = 0;
    private static $activeWorkflowIds = [];

    // The workflow + execution currently running, so async actions (webhooks)
    // can stamp their queue rows with the source. Set per run in runInner().
    private static $ctxWorkflowId    = null;
    private static $ctxExecutionId   = null;

    // GH #209. The company the running workflow belongs to (null = shared, or a
    // form's own action list) and the company its event belonged to. Saved and
    // restored around every run in run(): an action can dispatch an event whose
    // workflows run INSIDE this one, and coming back from them with their
    // company still set would let this workflow act as if it were theirs.
    private static ?int $ctxWorkflowTenant = null;
    private static ?int $ctxEventTenant    = null;

    // -----------------------------------------------------------------
    //  Catalogue — triggers, actions, operators, fields per trigger
    // -----------------------------------------------------------------

    /**
     * Events the engine knows about. Display labels are i18n-ready strings
     * but kept plain English here for simplicity in v1 — the editor UI
     * shows them as-is. Adding a trigger = one entry here + a single
     * dispatch() call from the corresponding module's save flow.
     *
     * All seven events are now wired from their host modules:
     *   ticket.*          — api/tickets/create_ticket.php + assign_ticket.php
     *   form.submitted    — api/forms/submit_form.php (after commit)
     *   task.completed    — api/tasks/save.php (on transition into a closed status)
     *   change.approved   — api/change-management/submit_cab_vote.php (CAB threshold)
     *                       + save.php (manual status edit to Approved)
     */
    public static function availableTriggers(): array
    {
        $t = [
            // ---- Rich domain events (specific payloads) ----
            'ticket.created'           => 'A ticket is created',
            'ticket.status_changed'    => 'A ticket\'s status changes',
            'ticket.priority_changed'  => 'A ticket\'s priority changes',
            // GH #298. Email tickets arrive with no category and get one at triage,
            // so "route by category" needs this as well as ticket.created.
            'ticket.category_changed'  => 'A ticket\'s category changes',
            'ticket.assigned'          => 'A ticket is assigned to an analyst',
            // #1566. Separate from ticket.assigned because it answers a different
            // question: which QUEUE owns the ticket, not who is working on it.
            'ticket.team_assigned'     => 'A ticket is assigned to a team',
            // Added for the notification bell (discussion #55), but useful in their
            // own right — until now nothing announced that somebody had said
            // something on a ticket, so no workflow could act on it either.
            'ticket.note_added'        => 'A note is added to a ticket',
            'ticket.reply_received'    => 'The requester replies to a ticket',
            // GH #560: an analyst's reply or forward has been sent from a ticket (email or a
            // chat channel) - includes/ticket_after_reply.php. Carries analyst_id, so
            // "Assign ticket to the analyst who replied" knows who.
            'ticket.analyst_replied'   => 'An analyst replied to a ticket',
            'ticket.deleted'           => 'A ticket is moved to the trash',
            'ticket.restored'          => 'A ticket is restored from the trash',
            'form.submitted'           => 'A form submission is received',
            // Catalogue requests (#928 + discussion #95). These three were being
            // dispatched by the approval code from the day it shipped, but were
            // never added here — and dispatch() matches on trigger_event, which
            // the editor can only offer from this list. So all three fired into
            // nothing: the approver was never told a request was waiting, and the
            // requester was never told the outcome. Registering them is the whole
            // fix; the dispatch calls were already correct.
            // ⚠️ '.rejected', NOT '.declined': the dispatch builds the event name
            // as 'catalogue_request.' . $decision, and $decision is validated
            // against ['approved','rejected'] — the same word the column and the
            // API contract use. The UI says "Reject" too, so there is no
            // code-name / screen-word split here to keep straight.
            'catalogue_request.submitted' => 'A catalogue request is submitted for approval',
            'catalogue_request.approved'  => 'A catalogue request is approved',
            'catalogue_request.rejected'  => 'A catalogue request is rejected',
            // GH #505 stage 2: an access service whose group is changed "through a workflow"
            // - any system FreeITSM has no connection for. The workflow sends it on
            // (send_webhook); the other system reports back on POST /access-changes/{id}/result.
            'access.change_approved'      => 'An access change is approved for another system (an access service set to Workflow)',
            // 7.0.0 PO stage 2 (discussion #559): fired by PurchaseOrdersService after each change
            // is saved - from the screens, the portal, REST and the AI alike.
            'purchase_order.registered'        => 'A purchase order is registered',
            'purchase_order.sent_for_approval' => 'A purchase order is sent for approval (or resubmitted after corrections)',
            'purchase_order.approved'          => 'A purchase order is fully approved',
            'purchase_order.returned'          => 'A purchase order is returned for corrections',
            'purchase_order.rejected'          => 'A purchase order is rejected',
            // 7.0.0 PO stage 3 (#533): moved into a status meaning Ordered, or Delivered.
            'purchase_order.ordered'           => 'A purchase order is marked ordered (sent to the supplier)',
            'purchase_order.delivered'         => 'A purchase order is marked delivered',
            // Logistics (#554): fired by LogisticsService after the change is saved - from the screens,
            // REST and other workflows alike. The named moves fire when a shipment's MEANING changes
            // (Dispatched -> In transit -> Out for delivery all mean In transit: dispatched fires once).
            'shipment.created'       => 'A shipment is created (Logistics)',
            'shipment.state_changed' => 'A shipment moves to another state',
            'shipment.dispatched'    => 'A shipment is dispatched (it leaves - its assets are locked)',
            'shipment.delivered'     => 'A shipment is delivered by the courier',
            'shipment.received'      => 'A shipment is received (its assets move or are assigned)',
            'shipment.exception'     => 'A shipment has a delivery exception',
            'shipment.closed'        => 'A shipment is closed',
            // Major incidents (wiki Major-Incidents-Design, stage 1): fired by MajorIncidentsService after
            // the change is saved. The ticket's payload rides along, so ticket actions work on them too.
            'major_incident.declared'   => 'A major incident is declared',
            'major_incident.resolved'   => 'A major incident is resolved',
            'major_incident.stood_down' => 'A major incident is stood down (declared in error)',
            // Stage 3: an update was sent - take it to Teams, Slack or a webhook from here.
            'major_incident.update_sent' => 'A major incident update is sent',
            // Stage 4: its post-incident review was completed.
            'major_incident.review_completed' => 'A major incident review is completed',
            // Stage 5: a playbook's stage steps - a workflow whose condition names the stage (major_incident.stage.id).
            'major_incident.stage_entered' => 'A major incident enters a stage of its playbook',
            // News (wiki News-Design): fired by NewsService after the change is saved - from the screens
            // and REST alike. A story belongs to no one company (it may reach several, or everyone), so
            // its runs are filed under no company: shared workflows run for it (workflow_tenancy.php).
            'news_story.published' => 'A news story is published (or scheduled to go live)',
            'news_story.withdrawn' => 'A news story is withdrawn',
            // GH #348: the requester withdrew it while it waited for approval.
            'catalogue_request.cancelled' => 'A catalogue request is cancelled by the requester',
            // GH #160 Part C1: one approval step passed and the request moved on to the next.
            'catalogue_request.step_passed' => 'A catalogue request passes an approval step',
            'task.created'             => 'A task is created',
            'task.assigned'            => 'A task is assigned to somebody',
            // GH #89. SEPARATE events, never a widened task.assigned: that one
            // carries a SCALAR task.assignee_id and every stored workflow reads
            // it, so turning it into a list would leave those workflows running
            // and silently matching nothing, while firing task.assigned once per
            // person would make a workflow that fired once fire four times.
            'task.collaborator_added'   => 'Somebody else is added to a task',
            'task.collaborator_removed' => 'Somebody else is taken off a task',
            // Also GH #89. Until now nothing announced that a task had been
            // commented on or moved, so nobody could be told and no workflow
            // could act on it — the same gap ticket.note_added closed.
            'task.comment_added'        => 'A comment is added to a task',
            'task.status_changed'       => 'A task\'s status changes',
            'task.due_date_changed'     => 'A task\'s due date changes',
            'task.completed'           => 'A task is marked complete',
            'task.deleted'             => 'A task is deleted',
            'change.created'           => 'A change request is created',
            'change.approved'          => 'A change request is approved',
            // #180: the approval round's life. TRAP: dispatched from ChangesService - both
            // halves, here AND there, or the event can never be heard.
            'change.submitted'         => 'A change request is submitted for approval',
            'change.resubmitted'       => 'A change request goes back for approval after an edit',
            'change.rejected'          => 'A change request is rejected',
            'change.approval_withdrawn' => 'A change request\'s approval is withdrawn',
            'change.deleted'           => 'A change request is deleted',
            'problem.created'          => 'A problem is created',
            'problem.status_changed'   => 'A problem\'s status changes',
            'problem.deleted'          => 'A problem is deleted',
            'asset.assigned'           => 'An asset is assigned to a user',
            'asset.unassigned'         => 'An asset is unassigned from a user',
            'cmdb.object.created'      => 'A CMDB object is created',
            'cmdb.object.updated'      => 'A CMDB object is updated',
            'cmdb.object.deleted'      => 'A CMDB object is deleted',
            'knowledge.published'      => 'A knowledge article is published',
            'knowledge.updated'        => 'A knowledge article is updated',
            'knowledge.archived'       => 'A knowledge article is archived (recycle bin)',
            'service_status.incident_created'  => 'A status-page incident is opened',
            'service_status.incident_updated'  => 'A status-page incident is updated',
            'service_status.incident_resolved' => 'A status-page incident is resolved',
            'service_status.incident_deleted'  => 'A status-page incident is deleted',
            'morning_check.recorded'   => 'A morning check result is recorded',
            'software.application_discovered' => 'A new software application is discovered',

            // ---- TIME-BASED events ----
            // These don't fire from a write path — nothing happened, TIME PASSED.
            // A scheduled job goes looking for them (cron/workflow_scheduled.php
            // and the SLA breach-check cron), and a fire-once ledger stops the
            // same still-true condition re-firing every few minutes. If those
            // crons aren't scheduled, these triggers never fire at all.
            'sla.warning'              => 'A ticket\'s SLA is approaching its deadline (time-based)',
            'sla.breached'             => 'A ticket\'s SLA has been breached (time-based)',
            // GH #504: reminders and auto-close. The days come from the workflows' own
            // Waiting · Days conditions - includes/ticket_waiting.php.
            'ticket.waiting'           => 'A ticket has waited a number of days in its status (time-based)',
            'contract.expiring'        => 'A contract is approaching its end date (time-based)',
            'contract.notice_due'      => 'A contract\'s last day to give notice is approaching (time-based)',   // GH #570
            'asset.warranty_expiring'  => 'An asset\'s warranty is approaching expiry (time-based)',
            // Domains (#154). Found by the Domains scheduled run (cron/domains.php, or
            // a short run when somebody opens the module), fire-once per window.
            'domain.expiring'          => 'A domain is approaching its expiry date (time-based)',
            'domain.ssl_expiring'      => 'A certificate on a domain is approaching expiry (time-based)',
            'domain.changed'           => 'Something important changed on a domain - name servers, registrar, locks, mail records (found by the daily check)',
            'domain.certificate_issued'=> 'A new certificate was issued for a domain (Certificate Transparency watch)',
            'domain.lookalike_found'   => 'A look-alike of a domain was found (look-alike scan)',
            // Projects (3.2.0) - includes/projects/alerts.php. Health and tolerances
            // are worked out, never stored, so these two are found by a scan (the
            // scheduled-trigger cron, opening the portfolio, or a change to the project).
            'project.health_changed'     => 'A project\'s health changes - green, amber or red (worked out, or set by hand)',
            'project.tolerance_breached' => 'A project goes beyond a time or risk tolerance',
            'project.stage_closed'       => 'A project stage, phase or sprint closes',
            'project.stage_due'          => 'A project stage ends in 7 days, and again the day before (time-based)',
            'project.milestone_due'      => 'A project milestone is 7 days away, and again the day before (time-based)',
            'project.milestone_missed'   => 'A project milestone\'s date passes without it being reached (time-based)',
            'project.milestone_reached'  => 'A project milestone is marked reached',
            'project.raid_escalated'     => 'A project RAID entry is escalated - it needs somebody above the project manager',
            'project.change_raised'      => 'A change request is raised on a project',
            'project.change_decided'     => 'A change request on a project is approved or rejected',
            'project.proposal_submitted' => 'A project is proposed and waits for approval',
            'project.proposal_decided'   => 'A project proposal is approved or rejected',
            'project.benefit_review_due' => 'A project benefit is due for review (time-based, also after the project closes)',
            'project.signoff_requested'  => 'Somebody is named to sign off an item at a project stage gate',
            'project.tasks_overdue'      => 'A project has overdue tasks - the digest (time-based: weekly or daily)',
            'project.approval_stalled'   => 'Something on a project has waited days for a decision (time-based)',
            'project.report_drafted'     => 'A scheduled project report is drafted (time-based)',
            // ── Starters & leavers (4.6.0) - includes/starters/service.php.
            'jml.case_created'           => 'A starter, mover or leaver case is opened',
            'jml.case_completed'         => 'A starter, mover or leaver case is marked done',
            'jml.steps_finished'         => 'Every step of a starter, mover or leaver case is finished',   // discussion #548
            // ── Issue trackers. NOT time-based: something genuinely happened —
            // a developer moved the issue or wrote a comment. The poll is only
            // how we find out, because a self-hosted install cannot be called.
            // They still depend on that poll running, and the trigger picker is
            // the only place a user learns that, hence the label.
            'tracker.issue_linked'         => 'A ticket is linked to an issue in a tracker',
            'tracker.issue_status_changed' => 'An issue\'s status changes in the tracker (needs the tracker poll)',
            'tracker.issue_comment_added'  => 'Someone comments on the issue in the tracker (needs the tracker poll)',
        ];
        // ---- Explicit created / updated / deleted for every CRUD + settings
        // entity. Generated from crudEntities() so the list stays maintainable,
        // but every entity.action still appears as its own trigger. ----
        foreach (self::crudEntities() as $key => $def) {
            $t["$key.created"] = $def[0] . ' is created';
            $t["$key.updated"] = $def[0] . ' is updated';
            $t["$key.deleted"] = $def[0] . ' is deleted';
        }
        return $t;
    }

    /**
     * GH #217. The module each trigger belongs to, by the event's first segment
     * ('task' in task.created, 'task_status' in task_status.updated). A segment
     * not listed - ticket.*, sla.*, tracker.*, the ticket lookups - belongs to
     * Tickets, which is never switched off.
     *
     * TRAP: a new trigger family for a switchable module goes here, or its
     * workflows keep firing while the module is off. tests/module-availability.php
     * fails for any trigger whose segment is in neither this map nor
     * TICKET_TRIGGER_SEGMENTS.
     */
    const TRIGGER_MODULES = [
        'form' => 'forms', 'catalogue_request' => 'forms', 'access' => 'forms',   // GH #505: access services live in Forms
        'task' => 'tasks', 'task_status' => 'tasks', 'task_priority' => 'tasks', 'task_tag' => 'tasks',
        'change' => 'changes', 'change_status' => 'changes', 'change_type' => 'changes',
        'change_priority' => 'changes', 'change_impact' => 'changes',
        'problem' => 'problems', 'problem_status' => 'problems', 'problem_priority' => 'problems',
        'asset' => 'assets', 'asset_type' => 'assets', 'asset_status' => 'assets', 'asset_location' => 'assets',
        'cmdb' => 'cmdb', 'cmdb_class' => 'cmdb', 'cmdb_property' => 'cmdb', 'cmdb_relationship_type' => 'cmdb',
        'knowledge' => 'knowledge',
        'service_status' => 'service-status', 'status_service' => 'service-status',
        'incident_status' => 'service-status', 'impact_level' => 'service-status',
        'morning_check' => 'morning-checks', 'morning_check_status' => 'morning-checks',
        'software' => 'software', 'software_licence' => 'software',
        'contract' => 'contracts', 'supplier' => 'contracts', 'supplier_contact' => 'contracts',
        'contract_status' => 'contracts', 'contract_term_tab' => 'contracts', 'payment_schedule' => 'contracts',
        'supplier_status' => 'contracts', 'supplier_type' => 'contracts',
        'domain' => 'domains', 'domain_status' => 'domains',
        'purchase_order' => 'purchase-orders',   // 7.0.0 PO stage 2
        'shipment' => 'logistics',   // #554
        'major_incident' => 'major-incidents',   // its workflows stop while the module is off
        'news_story' => 'news',   // News (wiki News-Design)
        'project' => 'projects',
        'jml' => 'starters',   // jml.* - Starters & leavers
        'calendar_event' => 'calendar', 'calendar_category' => 'calendar',
        'network_diagram' => 'network-mapper',
        // A Tickets feature with its own switch (slice 2): sla.warning / sla.breached.
        'sla' => 'sla',
    ];

    /** The trigger segments that belong to Tickets (never switched off) - the test's other half. */
    const TICKET_TRIGGER_SEGMENTS = ['ticket', 'tracker', 'ticket_status', 'ticket_priority', 'ticket_type', 'ticket_origin'];

    /** GH #217. The actions that belong to a switchable module; the rest are Tickets' or the engine's own. */
    const ACTION_MODULES = [
        'create_task'      => 'tasks',
        'set_task_status'  => 'tasks',   // GH #274
        'assign_task'      => 'tasks',
        'add_task_comment' => 'tasks',
        'create_project'   => 'projects',
        'attach_checklist' => 'checklists',
        'open_jml_case'    => 'starters',
        'set_po_status'     => 'purchase-orders',   // 7.0.0 PO stage 2
        'link_po_to_ticket' => 'purchase-orders',
        'set_shipment_state' => 'logistics',   // #554
    ];

    /**
     * GH #217. The switched-off module that stops this event's workflows - Workflows
     * itself, or the module the event belongs to - or null when nothing does.
     *
     * @param string $event  a trigger key, e.g. 'task.created'
     */
    private static function moduleOffFor(PDO $conn, string $event): ?string
    {
        if (!moduleIsEnabled($conn, 'workflow')) return 'workflow';
        $module = self::TRIGGER_MODULES[explode('.', $event, 2)[0]] ?? null;
        return ($module !== null && !moduleIsEnabled($conn, $module)) ? $module : null;
    }

    /**
     * GH #217. The triggers and actions a NEW workflow may use: those whose module
     * is switched on. The editor lists these; availableTriggers() and
     * availableActions() stay complete, so an existing workflow on a switched-off
     * module still loads, saves and shows what it was.
     *
     * @param array $items  availableTriggers() or availableActions(), keyed by trigger / action key
     * @param bool $actions  true for actions, false for triggers
     */
    public static function withoutSwitchedOff(PDO $conn, array $items, bool $actions): array
    {
        return array_filter($items, function ($key) use ($conn, $actions) {
            $module = $actions ? (self::ACTION_MODULES[$key] ?? null)
                               : (self::TRIGGER_MODULES[explode('.', (string)$key, 2)[0]] ?? null);
            return $module === null || moduleIsEnabled($conn, $module);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * CRUD + settings entities that each get explicit .created/.updated/.deleted
     * triggers. `[label, [condition field paths]]`. Domain entities carry a few
     * useful fields; settings/lookups carry just id + name (their own id isn't a
     * useful filter, but name is, and the .id/.name convention keeps the editor's
     * type inference happy).
     */
    private static function crudEntities(): array
    {
        // Every entity here is WIRED to fire from its module's write path (a
        // service method or a settings endpoint) — no dead triggers.
        return [
            // Domain entities
            'contract'          => ['A contract', ['contract.id', 'contract.title', 'contract.status_id', 'contract.supplier_id', 'contract.party_type', 'contract.customer_tenant_id', 'contract.customer_user_id']],
            'project'           => ['A project', ['project.id', 'project.code', 'project.name', 'project.status', 'project.health', 'project.methodology', 'project.owner_analyst_id', 'project.company_id', 'project.target_end_date']],
            'domain'            => ['A domain', ['domain.id', 'domain.name', 'domain.expiry_date', 'domain.status_id', 'domain.purpose', 'domain.owner_analyst_id', 'domain.registrar', 'domain.company_id', 'domain.customer_user_id', 'domain.security_grade']],
            'supplier'          => ['A supplier', ['supplier.id', 'supplier.name', 'supplier.status_id', 'supplier.type_id']],
            'supplier_contact'  => ['A supplier contact', ['supplier_contact.id', 'supplier_contact.name', 'supplier_contact.supplier_id']],
            'calendar_event'    => ['A calendar event', ['calendar_event.id', 'calendar_event.title', 'calendar_event.category_id']],
            'status_service'    => ['A monitored service', ['status_service.id', 'status_service.name']],
            'morning_check'     => ['A morning check', ['morning_check.id', 'morning_check.name']],
            'software_licence'  => ['A software licence', ['software_licence.id', 'software_licence.name']],
            'network_diagram'   => ['A network diagram', ['network_diagram.id', 'network_diagram.name']],
            // Settings / lookups
            'ticket_status'     => ['A ticket status', ['ticket_status.id', 'ticket_status.name']],
            'ticket_priority'   => ['A ticket priority', ['ticket_priority.id', 'ticket_priority.name']],
            'ticket_type'       => ['A ticket type', ['ticket_type.id', 'ticket_type.name']],
            'ticket_origin'     => ['A ticket origin', ['ticket_origin.id', 'ticket_origin.name']],
            'asset_type'        => ['An asset type', ['asset_type.id', 'asset_type.name']],
            'asset_status'      => ['An asset status', ['asset_status.id', 'asset_status.name']],
            'asset_location'    => ['An asset location', ['asset_location.id', 'asset_location.name']],
            'change_status'     => ['A change status', ['change_status.id', 'change_status.name']],
            'change_type'       => ['A change type', ['change_type.id', 'change_type.name']],
            'change_priority'   => ['A change priority', ['change_priority.id', 'change_priority.name']],
            'change_impact'     => ['A change impact', ['change_impact.id', 'change_impact.name']],
            'problem_status'    => ['A problem status', ['problem_status.id', 'problem_status.name']],
            'problem_priority'  => ['A problem priority', ['problem_priority.id', 'problem_priority.name']],
            'task_status'       => ['A task status', ['task_status.id', 'task_status.name']],
            'task_priority'     => ['A task priority', ['task_priority.id', 'task_priority.name']],
            'task_tag'          => ['A task tag', ['task_tag.id', 'task_tag.name']],
            'cmdb_class'        => ['A CMDB class', ['cmdb_class.id', 'cmdb_class.name']],
            'cmdb_property'     => ['A CMDB class property', ['cmdb_property.id', 'cmdb_property.name']],
            'cmdb_relationship_type' => ['A CMDB relationship type', ['cmdb_relationship_type.id', 'cmdb_relationship_type.name']],
            'contract_status'   => ['A contract status', ['contract_status.id', 'contract_status.name']],
            'domain_status'     => ['A domain status', ['domain_status.id', 'domain_status.name']],
            'contract_term_tab' => ['A contract term tab', ['contract_term_tab.id', 'contract_term_tab.name']],
            'payment_schedule'  => ['A payment schedule', ['payment_schedule.id', 'payment_schedule.name']],
            'supplier_status'   => ['A supplier status', ['supplier_status.id', 'supplier_status.name']],
            'supplier_type'     => ['A supplier type', ['supplier_type.id', 'supplier_type.name']],
            'calendar_category' => ['A calendar category', ['calendar_category.id', 'calendar_category.name']],
            'incident_status'   => ['A status-page incident status', ['incident_status.id', 'incident_status.name']],
            'impact_level'      => ['A status-page impact level', ['impact_level.id', 'impact_level.name']],
            'morning_check_status' => ['A morning check status', ['morning_check_status.id', 'morning_check_status.name']],
        ];
    }

    /**
     * Fire a CRUD / settings event: <entityKey>.<action> with a
     * {entityKey: {id, name}} payload matching the entity's condition fields.
     * $action is 'created' | 'updated' | 'deleted'. dispatch() is self-safe, so
     * call sites need no try/catch — a workflow hiccup can't affect the write.
     *
     * @param string $entityKey  the entity's key in crudEntities(), e.g. 'department'; also the payload key
     * @param string $action  'created', 'updated' or 'deleted'
     * @param int $id  the record's id
     * @param ?string $name  the record's display name; null when there is none (e.g. after a delete)
     */
    public static function emitCrud(string $entityKey, string $action, int $id, ?string $name = null): void
    {
        self::dispatch("{$entityKey}.{$action}", [$entityKey => ['id' => $id, 'name' => $name]]);
    }

    /**
     * Per-trigger field hints — the dotted paths into the payload that
     * are valid for `condition.field`. Used to populate the editor's
     * field dropdown so users aren't guessing.
     *
     * @param string $trigger  the trigger event key, e.g. 'ticket.created'; an unknown one gives []
     */
    public static function availableFields(string $trigger): array
    {
        // The full canonical ticket payload that every ticket.* event ships
        // (see api/tickets/assign_ticket.php + create_ticket.php). Listed
        // once and reused so a condition on, say, ticket.priority_id works
        // for *any* ticket trigger — not just the priority_changed one.
        $fullTicket = [
            'ticket.id', 'ticket.subject', 'ticket.priority_id', 'ticket.status_id',
            'ticket.department_id', 'ticket.type_id', 'ticket.assigned_analyst_id',
            'ticket.owner_id', 'ticket.origin_id', 'ticket.created_by',
            'ticket.requester_email',
            // GH #298. Filled in by withTicketCategory() for every ticket event, so
            // "a ticket in Hardware" is a condition on any ticket trigger.
            'ticket.category_id',
            // GH #504: the last message an analyst sent - filled only when a workflow uses it
            // (enrichWithLastMessage), the same way as the reply text of discussion #451.
            'last_message.text', 'last_message.from_name', 'last_message.sent', 'last_message.subject',
            // Discussion #539: the message the ticket was raised with - same loading and rules.
            'first_message.text', 'first_message.from_name', 'first_message.received', 'first_message.subject',
        ];
        $jmlFields     = ['jml_case.id', 'jml_case.kind', 'jml_case.person_name', 'jml_case.person_email', 'jml_case.user_id',
                          'jml_case.effective_date', 'jml_case.status', 'jml_case.template_name', 'jml_case.parent_task_id'];
        $projectFields = ['project.id', 'project.code', 'project.name', 'project.status', 'project.health', 'project.methodology',
                          'project.owner_analyst_id', 'project.owner_name', 'project.company_id', 'project.target_end_date'];
        $stageFields   = ['stage.id', 'stage.name', 'stage.kind', 'stage.end_date'];
        $milestoneFields = ['milestone.id', 'milestone.name', 'milestone.due_date', 'milestone.done_date', 'milestone.stage_id', 'milestone.state'];
        // Logistics (#554): the shipment as it is after the change - LogisticsService::fireWorkflow().
        $shipFields = ['shipment.id', 'shipment.reference', 'shipment.title', 'shipment.direction', 'shipment.purpose', 'shipment.state',
                       'shipment.state_id', 'shipment.meaning', 'shipment.from', 'shipment.to', 'shipment.to_person.id', 'shipment.to_person.name',
                       'shipment.to_person.email', 'shipment.courier', 'shipment.tracking_ref', 'shipment.tracking_url', 'shipment.expected_date',
                       'shipment.asset_count', 'shipment.created_by', 'shipment.url', 'tenant_id'];
        // Major incidents: MajorIncidentsService::dispatch() - the major incident, and its ticket ($fullTicket).
        // Stage 5: playbook and stage on every major incident trigger.
        $miFields = ['major_incident.id', 'major_incident.reference', 'major_incident.status', 'major_incident.summary',
                     'major_incident.playbook.id', 'major_incident.playbook.name', 'major_incident.stage.name',
                     'major_incident.bridge_url', 'major_incident.manager.id', 'major_incident.manager.name',
                     'major_incident.manager.email', 'major_incident.url', 'tenant_id'];
        $byTrigger = [
            // The team only on these two: ticketDispatchCreated() sends it, and
            // ticket.team_assigned is ABOUT a team (its own top-level team_id).
            // Offering it on triggers whose payload does not carry it would
            // promise a condition that can never match.
            'ticket.created'          => array_merge($fullTicket, ['ticket.assigned_team_id']),
            'ticket.team_assigned'    => array_merge($fullTicket, ['team_id']),
            'ticket.status_changed'   => array_merge($fullTicket, ['old_status_id', 'new_status_id']),
            'ticket.priority_changed' => array_merge($fullTicket, ['old_priority_id', 'new_priority_id']),
            'ticket.category_changed' => array_merge($fullTicket, ['old_category_id', 'new_category_id']),
            'ticket.assigned'         => array_merge($fullTicket, ['analyst_id', 'team_id']),
            'ticket.note_added'       => array_merge($fullTicket, ['note_id', 'is_internal']),
            // Discussion #451: the reply itself. enrichWithReply() fills these from reply.email_id;
            // reply.body / reply.new_text only when the workflow uses them (includes/workflow_reply.php).
            'ticket.analyst_replied'  => array_merge($fullTicket, ['analyst_id', 'kind', 'channel']),   // GH #560
            'ticket.reply_received'   => array_merge($fullTicket, ['source', 'reply.from', 'reply.from_name', 'reply.received',
                                                                   'reply.subject', 'reply.new_text', 'reply.body', 'reply.has_attachments']),
            'form.submitted' => [
                'form.id', 'form.name', 'submission.id', 'submission.email',
            ],
            // Catalogue requests. 'form.id' is the load-bearing one — it is how a
            // rule is scoped to a single catalogue item rather than every form on
            // the install. The approval events additionally carry the approver's
            // comment and, once granted, the ticket the request became.
            'catalogue_request.submitted' => [
                'form.id', 'form.name', 'submission.id', 'submission.email', 'approver.id',
            ],
            'catalogue_request.approved' => [
                'form.id', 'form.name', 'request.id', 'request.comment',
                'request.ticket_id', 'request.ticket_number', 'submission.email',
            ],
            'catalogue_request.rejected' => [
                'form.id', 'form.name', 'request.id', 'request.comment', 'submission.email',
            ],
            // GH #505 stage 2. access_change.report_to is the REST path the other system
            // posts its result to; person.directory_ids holds each connection's id for them.
            // 7.0.0 PO stage 2: the PO as it is now; approval.* says what happened (approval.comment
            // = the approver's note, or the reason for a return or a rejection).
            'purchase_order.registered' => ['purchase_order.id', 'purchase_order.number', 'purchase_order.title', 'purchase_order.direction', 'purchase_order.party',
                'purchase_order.their_reference', 'purchase_order.total', 'purchase_order.currency', 'purchase_order.status',
                'purchase_order.category', 'purchase_order.cost_centre', 'purchase_order.requested_by.id', 'purchase_order.requested_by.name',
                'purchase_order.requested_by.email', 'purchase_order.registered_by', 'purchase_order.url', 'tenant_id'],
            'purchase_order.sent_for_approval' => ['purchase_order.id', 'purchase_order.number', 'purchase_order.title', 'purchase_order.direction', 'purchase_order.party',
                'purchase_order.their_reference', 'purchase_order.total', 'purchase_order.currency', 'purchase_order.status',
                'purchase_order.category', 'purchase_order.cost_centre', 'purchase_order.requested_by.id', 'purchase_order.requested_by.name',
                'purchase_order.requested_by.email', 'purchase_order.registered_by', 'purchase_order.url', 'tenant_id', 'approval.chain', 'approval.step'],
            'purchase_order.approved' => ['purchase_order.id', 'purchase_order.number', 'purchase_order.title', 'purchase_order.direction', 'purchase_order.party',
                'purchase_order.their_reference', 'purchase_order.total', 'purchase_order.currency', 'purchase_order.status',
                'purchase_order.category', 'purchase_order.cost_centre', 'purchase_order.requested_by.id', 'purchase_order.requested_by.name',
                'purchase_order.requested_by.email', 'purchase_order.registered_by', 'purchase_order.url', 'tenant_id', 'approval.chain', 'approval.comment'],
            'purchase_order.returned' => ['purchase_order.id', 'purchase_order.number', 'purchase_order.title', 'purchase_order.direction', 'purchase_order.party',
                'purchase_order.their_reference', 'purchase_order.total', 'purchase_order.currency', 'purchase_order.status',
                'purchase_order.category', 'purchase_order.cost_centre', 'purchase_order.requested_by.id', 'purchase_order.requested_by.name',
                'purchase_order.requested_by.email', 'purchase_order.registered_by', 'purchase_order.url', 'tenant_id', 'approval.chain', 'approval.step', 'approval.comment'],
            'purchase_order.rejected' => ['purchase_order.id', 'purchase_order.number', 'purchase_order.title', 'purchase_order.direction', 'purchase_order.party',
                'purchase_order.their_reference', 'purchase_order.total', 'purchase_order.currency', 'purchase_order.status',
                'purchase_order.category', 'purchase_order.cost_centre', 'purchase_order.requested_by.id', 'purchase_order.requested_by.name',
                'purchase_order.requested_by.email', 'purchase_order.registered_by', 'purchase_order.url', 'tenant_id', 'approval.chain', 'approval.step', 'approval.comment'],
            'purchase_order.ordered' => ['purchase_order.id', 'purchase_order.number', 'purchase_order.title', 'purchase_order.direction', 'purchase_order.party',
                'purchase_order.their_reference', 'purchase_order.total', 'purchase_order.currency', 'purchase_order.status',
                'purchase_order.category', 'purchase_order.cost_centre', 'purchase_order.requested_by.id', 'purchase_order.requested_by.name',
                'purchase_order.requested_by.email', 'purchase_order.registered_by', 'purchase_order.url', 'tenant_id'],
            'purchase_order.delivered' => ['purchase_order.id', 'purchase_order.number', 'purchase_order.title', 'purchase_order.direction', 'purchase_order.party',
                'purchase_order.their_reference', 'purchase_order.total', 'purchase_order.currency', 'purchase_order.status',
                'purchase_order.category', 'purchase_order.cost_centre', 'purchase_order.requested_by.id', 'purchase_order.requested_by.name',
                'purchase_order.requested_by.email', 'purchase_order.registered_by', 'purchase_order.url', 'tenant_id'],
            'shipment.created'       => $shipFields,
            'shipment.state_changed' => array_merge($shipFields, ['old_state', 'old_meaning']),
            'shipment.dispatched'    => $shipFields,
            'shipment.delivered'     => $shipFields,
            'shipment.received'      => $shipFields,
            'shipment.exception'     => $shipFields,
            'shipment.closed'        => $shipFields,
            'major_incident.declared'   => array_merge($miFields, $fullTicket),
            'major_incident.resolved'   => array_merge($miFields, $fullTicket),
            'major_incident.stood_down' => array_merge($miFields, ['major_incident.stood_down_reason'], $fullTicket),
            'major_incident.update_sent' => array_merge($miFields, ['major_incident.update.message'], $fullTicket),
            'major_incident.review_completed' => array_merge($miFields, ['major_incident.review.due_date'], $fullTicket),
            'major_incident.stage_entered' => array_merge($miFields, ['major_incident.stage.id'], $fullTicket),
            // News: the story as it is after the change - NewsService::fireWorkflow().
            'news_story.published' => $newsFields = ['news_story.id', 'news_story.title', 'news_story.summary', 'news_story.state', 'news_story.topic',
                'news_story.is_everyone', 'news_story.companies', 'news_story.groups', 'news_story.audience_size', 'news_story.is_pinned',
                'news_story.confirm_required', 'news_story.confirm_by', 'news_story.publish_at', 'news_story.expire_at',
                'news_story.by.id', 'news_story.by.name', 'news_story.url', 'news_story.portal_url'],
            'news_story.withdrawn' => $newsFields,
            'access.change_approved' => [
                'access_change.id', 'access_change.action', 'access_change.service.id', 'access_change.service.name',
                'access_change.group.name', 'access_change.group.external_id', 'access_change.request_id', 'access_change.report_to',
                'person.id', 'person.email', 'person.username', 'person.name', 'person.employee_id', 'tenant_id',
            ],
            // GH #348: who was going to decide, as on .submitted, and why it was
            // withdrawn (request.reason; request.comment carries the same text so a
            // template written for .rejected reads it too).
            'catalogue_request.cancelled' => [
                'form.id', 'form.name', 'request.id', 'request.reason', 'request.comment',
                'submission.email', 'approver.id', 'approval_team.id',
            ],
            // GH #160 Part C1: the step that passed, the step it is on now ("2 of 3")
            // and who decides that one - so a rule can do something between steps.
            'catalogue_request.step_passed' => [
                'form.id', 'form.name', 'request.id', 'request.comment', 'step.passed', 'step.name',
                'step.position', 'step.count', 'submission.email', 'approver.id', 'approval_team.id',
            ],
            'task.created' => [
                'task.id', 'task.title', 'task.status_id', 'task.priority_id', 'task.assignee_id',
            ],
            'task.assigned' => [
                'task.id', 'task.title', 'task.status_id', 'task.priority_id', 'task.assignee_id',
            ],
            // ⚠️ task.assignee_id is still the OWNER on these two, deliberately,
            // so anything reading them the way it reads task.assigned finds the
            // person accountable. The person added or removed is collaborator_id.
            'task.collaborator_added' => [
                'task.id', 'task.title', 'task.status_id', 'task.priority_id',
                'task.assignee_id', 'task.collaborator_id',
            ],
            'task.collaborator_removed' => [
                'task.id', 'task.title', 'task.status_id', 'task.priority_id',
                'task.assignee_id', 'task.collaborator_id',
            ],
            'task.comment_added' => [
                'task.id', 'task.title', 'task.status_id', 'task.priority_id',
                'task.assignee_id', 'task.due_date', 'task.comment_id',
            ],
            'task.status_changed' => [
                'task.id', 'task.title', 'task.status_id', 'task.priority_id',
                'task.assignee_id', 'task.due_date',
            ],
            'task.due_date_changed' => [
                'task.id', 'task.title', 'task.status_id', 'task.priority_id',
                'task.assignee_id', 'task.due_date',
            ],
            'task.completed' => [
                'task.id', 'task.title', 'task.priority_id', 'task.assignee_id',
            ],
            'change.created' => [
                'change.id', 'change.title', 'change.status_id', 'change.priority_id',
                'change.type_id', 'change.risk', 'change.assigned_to_id',
            ],
            'change.approved' => [
                'change.id', 'change.title', 'change.risk', 'approver.id', 'round.route',
            ],
            'change.submitted'          => ['change.id', 'change.title', 'change.risk', 'round.route', 'round.no'],
            'change.resubmitted'        => ['change.id', 'change.title', 'change.risk', 'round.route', 'round.no', 'reason'],
            'change.rejected'           => ['change.id', 'change.title', 'change.risk', 'round.route', 'decided_by.id', 'reason'],
            'change.approval_withdrawn' => ['change.id', 'change.title', 'change.risk', 'round.route', 'reason'],
            'problem.created' => [
                'problem.id', 'problem.problem_number', 'problem.title', 'problem.status_id',
                'problem.priority_id', 'problem.assigned_analyst_id', 'problem.is_known_error', 'problem.company_id',
            ],
            'problem.status_changed' => [
                'problem.id', 'problem.problem_number', 'problem.title', 'problem.status_id',
                'problem.priority_id', 'problem.assigned_analyst_id', 'problem.company_id',
            ],
            // Tracker events carry the TICKET as well as the issue, because
            // everything a user wants to do on one of these — add a note, email
            // the requester, set a status — acts on the ticket. Without it the
            // triggers would be decorative.
            'tracker.issue_linked' => array_merge($fullTicket, [
                'tracker.key', 'tracker.url', 'tracker.provider', 'tracker.connection_name',
            ]),
            'tracker.issue_status_changed' => array_merge($fullTicket, [
                'tracker.key', 'tracker.url', 'tracker.provider', 'tracker.connection_name',
                'tracker.status_name', 'tracker.status_category', 'tracker.previous_category',
            ]),
            'tracker.issue_comment_added' => array_merge($fullTicket, [
                'tracker.key', 'tracker.url', 'tracker.provider', 'tracker.connection_name',
                'tracker.comment_author', 'tracker.comment_body',
            ]),
            'asset.assigned' => [
                'asset.id', 'asset.hostname', 'user.id', 'user.name',
            ],
            'asset.unassigned' => [
                'asset.id', 'asset.hostname', 'user.id', 'user.name',
            ],
            'ticket.deleted'   => $fullTicket,
            'ticket.restored'  => $fullTicket,
            'task.deleted'     => ['task.id', 'task.title', 'task.priority_id', 'task.assignee_id'],
            'change.deleted'   => ['change.id', 'change.title'],
            'problem.deleted'  => ['problem.id', 'problem.problem_number', 'problem.title'],
            'cmdb.object.created' => ['object.id', 'object.name', 'object.class_id', 'object.is_planned'],
            'cmdb.object.updated' => ['object.id', 'object.name', 'object.class_id'],
            'cmdb.object.deleted' => ['object.id', 'object.name', 'object.class_id'],
            'knowledge.published' => ['article.id', 'article.title'],
            'knowledge.updated'   => ['article.id', 'article.title'],
            'knowledge.archived'  => ['article.id', 'article.title'],
            'service_status.incident_created'  => ['incident.id', 'incident.title', 'incident.status_id'],
            'service_status.incident_updated'  => ['incident.id', 'incident.title', 'incident.status_id'],
            'service_status.incident_resolved' => ['incident.id', 'incident.title', 'incident.status_id'],
            'service_status.incident_deleted'  => ['incident.id', 'incident.title'],
            'morning_check.recorded' => ['check.id', 'check.name', 'result.status_id', 'result.status_name', 'result.date'],
            'software.application_discovered' => ['application.id', 'application.name', 'application.publisher'],

            // ---- Time-based ----
            // SLA events carry the FULL ticket (so an escalation can reassign,
            // reprioritise or message about the ticket itself) plus the SLA state.
            // `sla.target` is 'response' or 'resolution' — condition on it if you
            // only care about one.
            'sla.warning' => array_merge($fullTicket, [
                'sla.target', 'sla.percent', 'sla.remaining_minutes', 'sla.target_minutes',
            ]),
            // GH #504. waiting.days is the step that fired (what a condition tests);
            // waiting.actual is how long it has really waited, waiting.since when it began.
            'ticket.waiting' => array_merge($fullTicket, ['waiting.days', 'waiting.actual', 'waiting.since']),
            'sla.breached' => array_merge($fullTicket, [
                'sla.target', 'sla.overdue_minutes', 'sla.target_minutes',
            ]),
            // `window_days` is which reminder this is (90 / 30 / 7 / 1). One
            // emission per window, so "only tell me at 30 days" is a condition
            // rather than something the workflow has to schedule for itself.
            'contract.expiring' => [
                'contract.id', 'contract.number', 'contract.title', 'contract.end_date',
                'contract.days_remaining', 'contract.supplier_id', 'contract.supplier_name',
                'contract.party_type', 'contract.party_name', 'contract.customer_tenant_id', 'contract.customer_user_id',
                'window_days',
            ],
            // GH #570 - includes/workflow_scheduled.php workflowEmitContractNoticeDue().
            // notice.days_before is the lead time that fired (what a condition tests, and
            // where the lead times are read from); notice.decision is undecided until set.
            'contract.notice_due' => [
                'contract.id', 'contract.number', 'contract.title', 'contract.end_date',
                'contract.supplier_id', 'contract.supplier_name',
                'contract.party_type', 'contract.party_name', 'contract.customer_tenant_id', 'contract.customer_user_id',
                'notice.deadline', 'notice.days_before', 'notice.days_left', 'notice.termination', 'notice.term_type', 'notice.decision',
            ],
            'asset.warranty_expiring' => [
                'asset.id', 'asset.hostname', 'asset.warranty_end', 'asset.days_remaining',
                'window_days',
            ],
            // Domains (#154). days_remaining is negative once a domain has lapsed
            // (the chase), and `expired` says so without arithmetic.
            'domain.expiring' => [
                'domain.id', 'domain.name', 'domain.expiry_date', 'domain.status_id', 'domain.purpose',
                'domain.owner_analyst_id', 'domain.registrar', 'domain.company_id', 'days_remaining', 'expired',
            ],
            'domain.ssl_expiring' => [
                'domain.id', 'domain.name', 'domain.ssl_expiry_date', 'domain.owner_analyst_id', 'domain.company_id',
                'days_remaining', 'expired', 'certificate',   // a certificate recorded by hand: what it is for; '' for the checked one
            ],
            // `serious` is 1 when a lock was lost or the name/mail servers or the
            // registrar moved — what a hijack looks like; `summary` is the list.
            'domain.changed' => [
                'domain.id', 'domain.name', 'domain.owner_analyst_id', 'domain.company_id', 'serious', 'summary',
            ],
            'domain.certificate_issued' => ['domain.id', 'domain.name', 'count', 'issuers', 'names'],
            'domain.lookalike_found'    => ['domain.id', 'domain.name', 'count', 'lookalikes'],
            // Projects (3.2.0). from / to are green | amber | red; manual = set by hand.
            'project.health_changed'     => array_merge($projectFields, ['from', 'to', 'manual']),
            // kind: time (the target finish), stage_time (the active stage's end) or risk.
            'project.tolerance_breached' => array_merge($projectFields, ['kind', 'late_days', 'score', 'over_pct', 'basis', 'allowed']),
            // gate_decision is empty when the stage was closed by hand.
            'project.stage_closed'       => array_merge($projectFields, $stageFields, ['gate_decision', 'next_stage', 'unapproved_changes']),
            'project.stage_due'          => array_merge($projectFields, $stageFields, ['days_remaining', 'window_days']),
            // Milestones (3.3.0). late_days on reached: how long after its date (0 = on time).
            'project.milestone_due'      => array_merge($projectFields, $milestoneFields, ['days_remaining', 'window_days']),
            'project.milestone_missed'   => array_merge($projectFields, $milestoneFields, ['days_late']),
            'project.milestone_reached'  => array_merge($projectFields, $milestoneFields, ['late_days']),
            // 3.3.0. raid.type: risk | assumption | issue | dependency | decision | lesson; note = what is needed.
            'project.raid_escalated'     => array_merge($projectFields, ['raid.id', 'raid.type', 'raid.title', 'raid.due_date', 'raid.owner_analyst_id', 'note']),
            // 3.3.0 change control. status: proposed (raised) | approved | rejected; impact_days + later, impact_cost + more.
            'project.change_raised'      => array_merge($projectFields, $crFields = ['change_request.id', 'change_request.reference', 'change_request.title', 'change_request.status', 'change_request.impact_days', 'change_request.impact_cost', 'change_request.impact_scope', 'change_request.raised_by_id']),
            'project.change_decided'     => array_merge($projectFields, $crFields, ['change_request.decided_by_id', 'change_request.decision_notes']),
            // 3.3.0 intake. proposal.status: pending | approved | rejected. proposed_by_email is whoever asked on a form.
            'project.proposal_submitted' => array_merge($projectFields, $propFields = ['proposal.status', 'proposal.estimated_cost', 'proposal.estimated_benefit', 'proposal.business_case', 'proposal.proposed_by_name', 'proposal.proposed_by_email', 'proposal.proposed_by_analyst_id', 'proposal.submission_id']),
            'project.proposal_decided'   => array_merge($projectFields, $propFields, ['proposal.notes', 'proposal.decided_by_id']),
            'project.signoff_requested'  => array_merge($projectFields, ['item.id', 'item.title', 'item.analyst_id', 'stage.id', 'stage.name']),
            'project.tasks_overdue'      => array_merge($projectFields, ['count', 'period']),
            'project.approval_stalled'   => array_merge($projectFields, ['kind', 'item.id', 'item.title', 'waiting_days', 'since']),
            'project.report_drafted'     => array_merge($projectFields, ['report.id', 'report.kind', 'report.title', 'report.ai_drafted', 'report.schedule']),
            'project.benefit_review_due' => array_merge($projectFields, ['benefit.id', 'benefit.title', 'benefit.measure', 'benefit.unit', 'benefit.review_date', 'benefit.baseline_value', 'benefit.target_value', 'benefit.owner_analyst_id']),
            // Starters & leavers: StartersService::eventPayload().
            'jml.case_created'           => $jmlFields,
            'jml.case_completed'         => $jmlFields,
            'jml.steps_finished'         => $jmlFields,
        ];
        // GH #274: every task event carries the ticket the task belongs to (TasksService),
        // so a task workflow can act on its ticket - or check it has one.
        foreach ($byTrigger as $k => $f) {
            if (str_starts_with($k, 'task.') && !in_array('task.ticket_id', $f, true)) $byTrigger[$k][] = 'task.ticket_id';
        }
        if (isset($byTrigger[$trigger])) {
            return self::withCompanyField($byTrigger[$trigger]);
        }
        // CRUD / settings entity fallback: <entity>.created|updated|deleted.
        if (preg_match('/^(.+)\.(created|updated|deleted)$/', $trigger, $m)) {
            $crud = self::crudEntities();
            if (isset($crud[$m[1]])) {
                return self::withCompanyField($crud[$m[1]][1]);
            }
        }
        return [];
    }

    /**
     * GH #209. Every trigger offers `company.id` once an install has companies:
     * runInner() puts the event's company on the payload, so a SHARED workflow
     * can still say "only for Acme" or name the client in a message. Hidden on a
     * single-company install, where it could only ever be the one company.
     *
     * ⚠️ A condition is not the company boundary - anyone who can edit the
     * workflow can change it. The boundary is the workflow's own company.
     *
     * @param array $fields  the trigger's condition fields
     */
    private static function withCompanyField(array $fields): array
    {
        static $on = null;
        if ($on === null) {
            try { $on = workflowTenancyActive(connectToDatabase()); } catch (Throwable) { $on = false; }
        }
        if ($on && !in_array('company.id', $fields, true)) $fields[] = 'company.id';
        return $fields;
    }

    /**
     * Payload objects that can be hydrated into a whole record under
     * `<key>.full` — see enrichWithFullObjects() / fullObjectLoaders().
     *
     * ⚠️ MUST stay in step with the keys returned by fullObjectLoaders().
     * It's a separate list only because the merge-code picker needs the key
     * names without opening a database connection to build the loaders.
     */
    public const FULL_OBJECT_KEYS = [
        'ticket', 'change', 'problem', 'task', 'asset', 'article',
        'contract', 'supplier', 'calendar_event', 'software_licence', 'incident',
        'submission',   // GH #326/#327 - form.submitted and catalogue_request.*
    ];

    // -----------------------------------------------------------------
    //  Webhook message formats
    //
    //  A chat "preset" is nothing but a JSON body template with a
    //  {{message}} slot:
    //
    //      Slack   → {"text": "{{message}}"}
    //      Discord → {"content": "{{message}}"}
    //
    //  Which means the Custom (raw JSON) format already does everything a
    //  preset does — a preset is just a custom body somebody named. They were
    //  frozen into a PHP switch, so adding Google Chat or Mattermost meant a
    //  code change and a release. Now they're DATA: rows in
    //  webhook_message_formats, editable under Workflows → Settings.
    //
    //  These built-ins are the seed AND the fallback. If the table is missing,
    //  empty or unreadable, the engine uses these — a mangled setting must
    //  never be able to stop webhooks going out.
    //
    //  `custom` and `full` are deliberately NOT in here: they aren't
    //  message-wrapping formats, they're structurally different, and forcing
    //  them into this shape would be a lie.
    // -----------------------------------------------------------------
    public const BUILTIN_WEBHOOK_FORMATS = [
        'slack' => [
            'label'         => 'Slack',
            'body_template' => '{"text": "{{message}}"}',
            'url_pattern'   => 'hooks\.slack\.com',
            'markdown_hint' => 'Slack mrkdwn: *bold*, _italic_, `code`. Links are <https://example.com|like this>.',
        ],
        'teams' => [
            'label'         => 'Microsoft Teams',
            'body_template' => '{"@type": "MessageCard", "@context": "https://schema.org/extensions", "summary": "{{message}}", "text": "{{message}}"}',
            'url_pattern'   => 'webhook\.office\.com|office\.com/webhookb2|logic\.azure\.com',
            'markdown_hint' => 'Teams MessageCard: **bold**, *italic*, [link](https://example.com).',
        ],
        'discord' => [
            'label'         => 'Discord',
            'body_template' => '{"content": "{{message}}"}',
            'url_pattern'   => 'discord(app)?\.com/api/webhooks',
            'markdown_hint' => 'Discord markdown: **bold** (two asterisks — a single *asterisk* is italic). Emoji shortcodes like :rotating_light: work.',
        ],
        // Teams "Workflows" webhooks (channel → … → Workflows → "Post to a
        // channel when a webhook request is received") - the replacement for the
        // Office 365 connectors Microsoft switched off in May 2026. An Adaptive
        // Card, the shape those webhooks are built for, with an "Open in
        // FreeITSM" button on {{link}}: the ticket when there is one, otherwise
        // FreeITSM's front page - never empty, which a card's button must not be.
        // The older 'teams' MessageCard above is left exactly as it was, so a
        // workflow already using it sends what it always sent.
        'teams_workflows' => [
            'label'         => 'Microsoft Teams (Workflows card)',
            'body_template' => '{"type": "message", "attachments": [{"contentType": "application/vnd.microsoft.card.adaptive", "contentUrl": null, "content": {"$schema": "http://adaptivecards.io/schemas/adaptive-card.json", "type": "AdaptiveCard", "version": "1.4", "msteams": {"width": "Full"}, "body": [{"type": "TextBlock", "text": "{{message}}", "wrap": true}], "actions": [{"type": "Action.OpenUrl", "title": "Open in FreeITSM", "url": "{{link}}"}]}}]}',
            'url_pattern'   => 'logic\.azure\.com|powerplatform\.com|powerautomate\.com',
            'markdown_hint' => 'Teams card: **bold**, *italic*, [link](https://example.com), - a list item; a blank line starts a new paragraph.',
        ],
    ];

    /** Formats that are structurally special and stay in code. */
    public const RESERVED_FORMAT_KEYS = ['custom', 'full'];

    /**
     * Every message-wrapping format available on this install: the built-ins
     * plus whatever the admin has added. Cached per request.
     *
     * Falls back to the built-ins on ANY database problem — the engine has to
     * keep sending webhooks even if the formats table is missing or broken.
     */
    public static function webhookFormats(): array
    {
        static $formats = null;
        if ($formats !== null) return $formats;

        $formats = self::BUILTIN_WEBHOOK_FORMATS;
        try {
            $conn = connectToDatabase();
            $rows = $conn->query(
                "SELECT format_key, label, body_template, url_pattern, markdown_hint
                   FROM webhook_message_formats
                  WHERE is_active = 1
                  ORDER BY display_order, label"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $key = strtolower(trim((string)$r['format_key']));
                if ($key === '' || in_array($key, self::RESERVED_FORMAT_KEYS, true)) continue;
                $formats[$key] = [
                    'label'         => (string)$r['label'],
                    'body_template' => (string)$r['body_template'],
                    'url_pattern'   => $r['url_pattern']   !== null ? (string)$r['url_pattern']   : null,
                    'markdown_hint' => $r['markdown_hint'] !== null ? (string)$r['markdown_hint'] : null,
                ];
            }
        } catch (Exception) {
            // Table not created yet (pre-Database-Verify), or unreadable.
            // The built-ins above already cover Slack / Teams / Discord.
        }
        return $formats;
    }

    /**
     * Render a format's JSON body template.
     *
     * ⚠️ THE ESCAPING POINT. We do NOT string-substitute into the raw template
     * text: a message containing a double quote, a backslash or a newline would
     * produce invalid JSON (or, worse, let a crafted message inject structure
     * into the payload). Instead we DECODE the template, walk it, substitute
     * inside the string VALUES, and re-encode — so json_encode does the
     * escaping, exactly as the old hardcoded array-then-encode approach did.
     *
     * @param string $template  the format's JSON body template with {{message}} and other merge codes
     * @param string $message  the action's rendered message, put into {{message}}
     * @param array $payload  the run's event payload, for the other merge codes
     */
    private static function renderFormatBody(string $template, string $message, array $payload): string
    {
        $decoded = json_decode($template, true);
        if ($decoded === null && strtolower(trim($template)) !== 'null') {
            throw new Exception('this message format\'s JSON template is not valid JSON: ' . json_last_error_msg());
        }
        $vars = $payload;
        $vars['message'] = $message;   // {{message}} is what the format wraps

        $walk = function ($node) use (&$walk, $vars) {
            if (is_string($node)) return self::renderTemplate($node, $vars);
            if (is_array($node)) {
                $out = [];
                foreach ($node as $k => $v) $out[$k] = $walk($v);
                return $out;
            }
            return $node;
        };

        return json_encode($walk($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Records whose human-facing REFERENCE differs from their internal id.
     *
     * `{{ticket.id}}` is the database row id (83). The thing a requester quotes
     * back at you — and the thing that belongs in an email subject or a chat
     * alert — is the ticket NUMBER ("ETC-623-64409"). They are not the same, and
     * only one of them means anything outside the database.
     *
     * Exposed as `{{<object>.number}}`. Deliberately NOT "ref": the app and the
     * schema both call this a number (`tickets.ticket_number`), and inventing a
     * third word for it would just add a synonym to learn.
     *
     * Changes and tasks have no reference column, so they get nothing here —
     * their id IS their identity today.
     */
    private const RECORD_REFERENCE_COLUMNS = [
        'ticket'  => ['table' => 'tickets',  'column' => 'ticket_number'],
        'problem' => ['table' => 'problems', 'column' => 'problem_number'],
    ];

    /**
     * Add `{{<object>.number}}` beside `{{<object>.id}}` wherever the record has
     * a human-facing reference. Cached; never clobbers a value the host module
     * already supplied (problem.* triggers ship `problem.problem_number`
     * themselves, and that stays authoritative).
     *
     * @param array $payload  the event payload; ticket.id and problem.id gain a .number beside them
     */
    public static function enrichWithReferences(PDO $conn, array $payload): array
    {
        static $cache = [];
        foreach (self::RECORD_REFERENCE_COLUMNS as $obj => $spec) {
            $id = self::dotGet($payload, $obj . '.id');
            if ($id === null || $id === '' || !is_numeric($id)) continue;
            if (self::dotGet($payload, $obj . '.number') !== null) continue;

            $key = $spec['table'] . ':' . (int)$id;
            if (!array_key_exists($key, $cache)) {
                try {
                    $stmt = $conn->prepare(sprintf(
                        'SELECT %s FROM `%s` WHERE id = ? LIMIT 1', $spec['column'], $spec['table']
                    ));
                    $stmt->execute([(int)$id]);
                    $v = $stmt->fetchColumn();
                    $cache[$key] = ($v === false || $v === null) ? null : (string)$v;
                } catch (Exception) {
                    $cache[$key] = null;
                }
            }
            if ($cache[$key] !== null) self::dotSet($payload, $obj . '.number', $cache[$key]);
        }
        return $payload;
    }

    /**
     * Everything a merge code might need that the raw event payload doesn't
     * carry: readable lookup names, and human-facing record references.
     *
     * ONE entry point, called by the engine at run time AND by the Send-test
     * preview — so the preview cannot drift from what production actually sends
     * (the failure that made the old hand-written sample payload a liability).
     *
     * @param array $payload  the event payload as dispatched (plus {{event}})
     */
    public static function enrichPayloadForTemplates(PDO $conn, array $payload): array
    {
        $payload = self::enrichWithLookupNames($conn, $payload);
        $payload = self::enrichWithReferences($conn, $payload);
        $payload = self::enrichWithTaskTicket($conn, $payload);
        $payload = self::enrichWithTicketCustom($conn, $payload);
        return self::enrichWithLinks($conn, $payload);
    }

    /**
     * Discussion #304 (slice 5 of wiki Workflow-Order-Design): the ticket's custom fields as
     * {{ticket.custom.<field name>}} - by the field's NAME as people see it ("Start date"),
     * the way a form's answers are {{submission.fields.<label>}} - so a child ticket's
     * description can say "New starter: {{ticket.custom.Start date}}". The value is the one
     * a person reads (TicketFieldsService::displayValue(): "Yes", "2026-12-01"). Only the
     * fields the ticket has (its company and type); a field left empty is an empty string, so
     * the code never shows as itself. Never clobbers; a failure adds nothing.
     *
     * @param array $payload  the event payload
     */
    public static function enrichWithTicketCustom(PDO $conn, array $payload): array
    {
        $id = self::dotGet($payload, 'ticket.id');
        if ($id === null || $id === '' || !is_numeric($id) || self::dotGet($payload, 'ticket.custom') !== null) return $payload;
        try {
            require_once dirname(__DIR__, 2) . '/includes/services/ticket_fields.php';
            if (!TicketFieldsService::schemaReady($conn)) return $payload;
            $st = $conn->prepare("SELECT id, tenant_id, ticket_type_id FROM tickets WHERE id = ?");
            $st->execute([(int)$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) return $payload;
            $defs = TicketFieldsService::fieldsForTicket($conn, $row);
            if (!$defs) return $payload;
            $values = TicketFieldsService::values($conn, (int)$id, $defs);
            $custom = [];
            foreach ($defs as $key => $d) {
                $custom[(string)$d['label']] = (string)(TicketFieldsService::displayValue($d, $values[$key] ?? null) ?? '');
            }
            self::dotSet($payload, 'ticket.custom', $custom);
        } catch (Throwable $e) {
            error_log('workflow ticket.custom: ' . $e->getMessage());
        }
        return $payload;
    }

    /**
     * GH #274: {{task.ticket_number}}, {{task.ticket_subject}} and {{task.ticket_url}} beside
     * {{task.ticket_id}}. Kept under `task` on purpose - see TasksService::taskTicketId().
     * Never clobbers; a missing ticket (deleted, or none) simply adds nothing.
     *
     * @param array $payload  the event payload
     */
    public static function enrichWithTaskTicket(PDO $conn, array $payload): array
    {
        $id = self::dotGet($payload, 'task.ticket_id');
        if ($id === null || $id === '' || !is_numeric($id) || (int)$id <= 0) return $payload;
        try {
            $st = $conn->prepare('SELECT ticket_number, subject FROM tickets WHERE id = ?');
            $st->execute([(int)$id]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) { $t = false; }
        if (!$t) return $payload;
        if (self::dotGet($payload, 'task.ticket_number') === null) self::dotSet($payload, 'task.ticket_number', (string)$t['ticket_number']);
        if (self::dotGet($payload, 'task.ticket_subject') === null) self::dotSet($payload, 'task.ticket_subject', (string)$t['subject']);
        if (self::dotGet($payload, 'task.ticket_url') === null) {
            try {
                require_once dirname(__DIR__, 2) . '/includes/public_url.php';
                self::dotSet($payload, 'task.ticket_url', rtrim(publicBaseUrl($conn), '/') . '/' . self::RECORD_LINKS['ticket'] . (int)$id);
            } catch (Throwable) { /* a missing link must never break a run */ }
        }
        return $payload;
    }

    /** Records with a page of their own, and its address under the app root. */
    private const RECORD_LINKS = [
        'ticket' => 'tickets/?ticket_id=',
    ];

    /**
     * Discussion #451: the requester's reply, from `reply.email_id` (includes/workflow_reply.php).
     *
     * Without $withText: the short fields - reply.from, from_name, received, subject,
     * has_attachments. With it: reply.body and reply.new_text as well. runInner() asks for the
     * text only after the run's payload is stored, and only when the workflow mentions it.
     * Never clobbers a value already on the payload (a Test fire's made-up reply stays as typed).
     *
     * @param array $payload  the run's payload
     * @param bool $withText  true to load the reply's text too
     */
    public static function enrichWithReply(PDO $conn, array $payload, bool $withText): array
    {
        $id = self::dotGet($payload, 'reply.email_id');
        if ($id === null || !is_numeric($id) || (int)$id <= 0) return $payload;
        try {
            require_once dirname(__DIR__, 2) . '/includes/workflow_reply.php';
            $fields = workflowReplyFields($conn, (int)$id);
            if ($withText && $fields) $fields += workflowReplyText($conn, (int)$id);
            foreach ($fields as $k => $v) {
                if (self::dotGet($payload, 'reply.' . $k) === null) self::dotSet($payload, 'reply.' . $k, $v);
            }
        } catch (Throwable $e) {
            error_log('[WorkflowEngine] reply fields: ' . $e->getMessage());   // the codes are blank, the run goes on
        }
        return $payload;
    }

    /**
     * Discussion #451: the payload one action sees. On a CONFIDENTIAL ticket the reply's text is
     * blank for every action but Send email, whose recipients are already held to the requester
     * and analysts (ticketEmailRecipientsAllowed()) - the same rule as {{ticket.full}}, so a
     * confidential reply cannot be copied into an ordinary ticket, a task or a chat post.
     * (Webhooks, Slack and Teams are cut down by ticketRedactForOutbound() anyway.)
     *
     * @param string $type  the action type
     * @param array $payload  the run's payload
     */
    private static function replyTextForAction(string $type, array $payload): array
    {
        if ($type === 'send_email') return $payload;
        $has = false;
        foreach (['body', 'new_text'] as $k) if (($payload['reply'][$k] ?? '') !== '') $has = true;
        if (($payload['last_message']['text'] ?? '') !== '') $has = true;   // GH #504, same rule
        if (($payload['first_message']['text'] ?? '') !== '') $has = true;  // discussion #539, same rule
        if (!$has) return $payload;
        $tid = (int)($payload['ticket']['id'] ?? ($payload['ticket_id'] ?? 0));
        try {
            require_once dirname(__DIR__, 2) . '/includes/ticket_sensitivity.php';
            $confidential = $tid > 0 && ticketIsConfidential(connectToDatabase(), $tid);
        } catch (Throwable) {
            $confidential = true;   // could not check: treat it as confidential
        }
        if ($confidential) {
            if (isset($payload['reply']) && is_array($payload['reply'])) $payload['reply']['body'] = $payload['reply']['new_text'] = '';
            if (isset($payload['last_message']) && is_array($payload['last_message'])) $payload['last_message']['text'] = '';
            if (isset($payload['first_message']) && is_array($payload['first_message'])) $payload['first_message']['text'] = '';
        }
        return $payload;
    }

    /**
     * GH #504: {{last_message.text}}, .from_name, .sent and .subject - the last message an
     * analyst sent on the run's ticket (workflowLastAnalystMessage()). Loaded only for a
     * workflow that uses them, after the run's snapshot, so the text is not copied into the
     * run history. Never clobbers a value already in the payload.
     *
     * @param array $payload  the run's payload
     */
    public static function enrichWithLastMessage(PDO $conn, array $payload): array
    {
        $tid = (int)($payload['ticket']['id'] ?? ($payload['ticket_id'] ?? 0));
        if ($tid <= 0 || isset($payload['last_message'])) return $payload;
        try {
            require_once dirname(__DIR__, 2) . '/includes/workflow_reply.php';
            $payload['last_message'] = workflowLastAnalystMessage($conn, $tid);
        } catch (Throwable $e) {
            error_log('[WorkflowEngine] last message: ' . $e->getMessage());   // the codes are blank, the run goes on
        }
        return $payload;
    }

    /**
     * Discussion #539: {{first_message.text}}, .from_name, .received and .subject - the message
     * the ticket was raised with (workflowFirstMessage()). Loaded only for a workflow that uses
     * them, after the run's snapshot, exactly as enrichWithLastMessage(). Never clobbers a value
     * already in the payload (a Test fire's made-up text stays as typed).
     *
     * @param array $payload  the run's payload
     */
    public static function enrichWithFirstMessage(PDO $conn, array $payload): array
    {
        $tid = (int)($payload['ticket']['id'] ?? ($payload['ticket_id'] ?? 0));
        if ($tid <= 0 || isset($payload['first_message'])) return $payload;
        try {
            require_once dirname(__DIR__, 2) . '/includes/workflow_reply.php';
            $payload['first_message'] = workflowFirstMessage($conn, $tid);
        } catch (Throwable $e) {
            error_log('[WorkflowEngine] first message: ' . $e->getMessage());   // the codes are blank, the run goes on
        }
        return $payload;
    }

    /**
     * Addresses a message can link to, absolute so they work from a chat app or
     * an email: {{app.url}} (FreeITSM's front page), {{ticket.url}} (that
     * ticket), and {{link}} - the record's page when the event has one, else the
     * front page. {{link}} is what a card's button points at, because a button
     * with an empty address is refused outright by Teams.
     *
     * Never clobbers a value the host module already supplied.
     *
     * @param array $payload  the event payload
     */
    public static function enrichWithLinks(PDO $conn, array $payload): array
    {
        require_once dirname(__DIR__, 2) . '/includes/public_url.php';
        try {
            $root = rtrim(publicBaseUrl($conn), '/') . '/';
        } catch (Throwable) {
            return $payload;   // a missing link must never break a run
        }
        if (self::dotGet($payload, 'app.url') === null) self::dotSet($payload, 'app.url', $root);
        $link = null;
        foreach (self::RECORD_LINKS as $obj => $path) {
            $id = self::dotGet($payload, $obj . '.id');
            if ($id === null || $id === '' || !is_numeric($id)) continue;
            if (self::dotGet($payload, $obj . '.url') === null) self::dotSet($payload, $obj . '.url', $root . $path . (int)$id);
            $link ??= (string)self::dotGet($payload, $obj . '.url');
        }
        if (!isset($payload['link'])) $payload['link'] = $link ?? $root;
        return $payload;
    }

    /**
     * The `_name` merge code that pairs with a lookup id field.
     *
     *   ticket.priority_id        → ticket.priority_name
     *   ticket.created_by         → ticket.created_by_name   (no _id to strip)
     *   approver.id               → approver.name
     *
     * Returns null if there's nothing sensible to derive.
     *
     * @param string $idPath  a lookup id's dotted path, e.g. 'ticket.priority_id'
     */
    private static function lookupNamePath(string $idPath): ?string
    {
        if (str_ends_with($idPath, '_id'))  return substr($idPath, 0, -3) . '_name';
        if (str_ends_with($idPath, '.id'))  return substr($idPath, 0, -3) . '.name';
        if ($idPath === '')                 return null;
        return $idPath . '_name';   // e.g. created_by → created_by_name
    }

    /**
     * Resolve one lookup id to its human label (cached per request — a ticket
     * payload touches ~6 of these and the same status/priority recurs across a
     * fan-out, so the cache earns its keep).
     *
     * @param array $spec  a FIELD_LOOKUP_TABLES entry (table, label_col)
     * @param int $id  the lookup row's id
     */
    private static function lookupLabel(PDO $conn, array $spec, int $id): ?string
    {
        static $cache = [];
        $key = $spec['table'] . ':' . $id;
        if (array_key_exists($key, $cache)) return $cache[$key];
        try {
            $stmt = $conn->prepare(sprintf(
                'SELECT %s AS label FROM `%s` WHERE id = ? LIMIT 1',
                $spec['label_col'], $spec['table']
            ));
            $stmt->execute([$id]);
            $v = $stmt->fetchColumn();
            $cache[$key] = ($v === false || $v === null) ? null : (string)$v;
        } catch (Exception) {
            $cache[$key] = null;   // a missing lookup table must never break a run
        }
        return $cache[$key];
    }

    /**
     * Add a human-readable `_name` beside every lookup id the payload carries.
     *
     * WHY: `{{ticket.priority_id}}` renders as `4`. In a Slack message that is
     * useless — nobody reading the channel knows what priority 4 is. This makes
     * `{{ticket.priority_name}}` ("Critical") available everywhere a merge code
     * can be used, resolved from the same FIELD_LOOKUP_TABLES registry that
     * powers the condition dropdowns, so a new lookup field gets its name code
     * for free.
     *
     * NEVER CLOBBERS an existing value: `form.submitted` already ships a real
     * `form.name` in its payload, and the host module's value wins over anything
     * we'd derive from `form.id`.
     *
     * @param array $payload  the event payload; each lookup id in FIELD_LOOKUP_TABLES gains a _name twin
     */
    public static function enrichWithLookupNames(PDO $conn, array $payload): array
    {
        foreach (self::FIELD_LOOKUP_TABLES as $idPath => $spec) {
            $id = self::dotGet($payload, $idPath);
            if ($id === null || $id === '' || !is_numeric($id)) continue;

            $namePath = self::lookupNamePath($idPath);
            if ($namePath === null) continue;
            if (self::dotGet($payload, $namePath) !== null) continue;   // host module's value wins

            $label = self::lookupLabel($conn, $spec, (int)$id);
            if ($label === null) continue;

            self::dotSet($payload, $namePath, $label);
        }
        return $payload;
    }

    /**
     * Dotted-path setter — the write twin of dotGet().
     *
     * @param array $haystack  the array to write into, by reference; missing levels are created
     * @param string $path  the dotted path, e.g. 'ticket.number'
     * @param mixed $value  the value to put there
     */
    private static function dotSet(array &$haystack, string $path, $value): void
    {
        $parts = explode('.', $path);
        $ref = &$haystack;
        foreach ($parts as $i => $p) {
            if ($i === count($parts) - 1) { $ref[$p] = $value; return; }
            if (!isset($ref[$p]) || !is_array($ref[$p])) $ref[$p] = [];
            $ref = &$ref[$p];
        }
    }

    /**
     * A sentence beside a merge code that needs more than its name (discussion #451).
     */
    private const FIELD_NOTES = [
        'reply.new_text'        => 'What the requester just wrote, without the quoted emails underneath. Plain text. When the quoted part cannot be found it is the whole reply. Empty on a confidential ticket except in Send email.',
        'reply.body'            => 'The reply as it shows on the ticket. Plain text, cut short after about 10,000 characters. Empty on a confidential ticket except in Send email.',
        'reply.from'            => 'The email address the reply came from.',
        'reply.from_name'       => 'The name the reply came from, as it arrived.',
        'reply.received'        => 'When the reply arrived.',
        'reply.subject'         => 'The subject line of the reply.',
        'reply.has_attachments' => 'Yes when the reply has files attached. The files stay on the ticket.',
        'first_message.text'    => 'The request the ticket was raised with, as plain text, without any quoted emails underneath. Empty on a confidential ticket except in Send email.',
        'first_message.from_name' => 'Who the first message came from - their name, or their address when it had no name.',
        'first_message.received'  => 'When the ticket was raised.',
    ];

    /**
     * The merge codes (`{{variables}}`) a workflow on `$trigger` can actually
     * resolve — the catalogue behind the editor's variable picker.
     *
     * This is deliberately a DIFFERENT list from availableFields(): that one
     * answers "what can I write a condition on" (scalars only), while this one
     * answers "what can I paste into a message". The two overlap but aren't the
     * same — `{{event}}` is a valid merge code and a useless condition field;
     * `{{ticket.full}}` is a whole JSON object, meaningless in a comparison.
     *
     * Why it matters: renderTemplate() resolves an unknown path to an EMPTY
     * STRING. So a knowledge.published workflow whose webhook body says
     * {{ticket.subject}} doesn't fail — it silently posts a blank. Offering
     * only the codes the trigger can really resolve is what stops that.
     *
     * Returns [['path' => ..., 'label' => ..., 'note' => ...], ...].
     *
     * @param string $trigger  the trigger event key, e.g. 'ticket.created'
     */
    public static function availableVariables(string $trigger): array
    {
        $vars = [[
            'path'  => 'event',
            'label' => 'Event name',
            'note'  => 'The trigger that fired — "' . $trigger . '"',
        ], [
            'path'  => 'link',
            'label' => 'Link',
            'note'  => 'The page this is about - the ticket when there is one, otherwise FreeITSM\'s front page. A full address, so it works from a chat app or an email.',
        ], [
            'path'  => 'app.url',
            'label' => 'FreeITSM address',
            'note'  => 'The front page, as a full address.',
        ]];

        $fields = self::availableFields($trigger);
        foreach (self::RECORD_LINKS as $obj => $path) {
            if (!in_array($obj . '.id', $fields, true)) continue;
            $vars[] = [
                'path'  => $obj . '.url',
                'label' => self::humaniseSegment($obj) . ' · Link',
                'note'  => 'The full address of this ' . $obj . ' in FreeITSM.',
            ];
        }

        // GH #274: the task's ticket (enrichWithTaskTicket()).
        if (in_array('task.ticket_id', $fields, true)) {
            $vars[] = ['path' => 'task.ticket_number',  'label' => 'Task · Ticket number',  'note' => 'The reference of the ticket this task belongs to, e.g. ETC-623-64409. Empty when the task has no ticket.'];
            $vars[] = ['path' => 'task.ticket_subject', 'label' => 'Task · Ticket subject', 'note' => 'The subject of the ticket this task belongs to.'];
            $vars[] = ['path' => 'task.ticket_url',     'label' => 'Task · Ticket link',    'note' => 'The full address of the task\'s ticket in FreeITSM.'];
        }

        // {{<object>.number}} — the reference a human quotes, e.g. ETC-623-64409,
        // as opposed to {{ticket.id}} which is the database row id (83). Offered
        // wherever the trigger carries that object's id.
        foreach (self::RECORD_REFERENCE_COLUMNS as $obj => $spec) {
            if (!in_array($obj . '.id', $fields, true)) continue;
            if (in_array($obj . '.number', $fields, true)) continue;   // host already ships one
            $vars[] = [
                'path'  => $obj . '.number',
                'label' => self::humaniseSegment($obj) . ' · Number',
                'note'  => 'The reference people actually quote, e.g. ETC-623-64409 — not the internal id.',
            ];
        }

        foreach ($fields as $path) {
            $human    = self::humaniseFieldPath($path);
            $hasTwin  = isset(self::FIELD_LOOKUP_TABLES[$path]);
            $namePath = $hasTwin ? self::lookupNamePath($path) : null;
            // form.submitted already ships a real form.name — don't offer it twice.
            if ($namePath !== null && in_array($namePath, $fields, true)) $namePath = null;

            // Every lookup id gets a human-readable twin. {{ticket.priority_id}}
            // renders "4"; {{ticket.priority_name}} renders "Critical" — which is
            // the one you actually want in a message a person will read.
            //
            // So the NAME gets the plain label ("Ticket · Priority") and the id is
            // marked as such. Labelling them the other way round hands the natural-
            // sounding name to the field that renders a meaningless number.
            $vars[] = [
                'path'  => $path,
                'label' => $namePath !== null ? $human . ' (id)' : $human,
                'note'  => $namePath !== null ? 'The numeric id — usually you want the name instead.' : (self::FIELD_NOTES[$path] ?? ''),
            ];
            if ($namePath === null) continue;
            $vars[] = [
                'path'  => $namePath,
                'label' => $human,
                'note'  => 'The readable name, e.g. "Critical" rather than "4".',
            ];
        }

        // Whole-record codes, but only for objects this trigger actually carries
        // AND that we know how to hydrate.
        $seen = [];
        foreach ($fields as $path) {
            $obj = !str_contains($path, '.') ? null : explode('.', $path)[0];
            if ($obj === null || isset($seen[$obj])) continue;
            $seen[$obj] = true;
            if (!in_array($obj, self::FULL_OBJECT_KEYS, true)) continue;
            $vars[] = [
                'path'  => $obj . '.full',
                'label' => self::humaniseSegment($obj) . ' · whole record',
                'note'  => 'The entire record as JSON — the same shape the REST API returns. Any field of it works by path too, in every action: {{' . $obj . '.full.id}}.',
            ];
        }

        // What an earlier action produced. Open-ended in the same way a form's
        // answers are — the keys depend on which actions the author picked — so
        // advertise the shape rather than pretending to enumerate it.
        $vars[] = [
            'path'  => 'last.ticket_id',
            'label' => 'Earlier action · what the previous one produced',
            'note'  => 'The action immediately before this one, e.g. {{last.ticket_id}} after "Create a ticket". Use {{steps.1.ticket_id}} to reach a specific action by its number instead.',
        ];

        // Discussion #304: a ticket's custom fields, by name (enrichWithTicketCustom()).
        if (in_array('ticket.id', $fields, true)) {
            $vars[] = [
                'path'  => 'ticket.custom.Your field name',
                'label' => 'Ticket · any custom field, by name',
                'note'  => 'Replace "Your field name" with the custom field\'s name exactly as it appears on the ticket, e.g. {{ticket.custom.Start date}}. Empty when the field is not filled in.',
            ];
        }

        // A form's answers are keyed by the labels the form author chose, so
        // they can't be enumerated ahead of time. Advertise the shape instead.
        if (in_array($trigger, self::SUBMISSION_FIELD_TRIGGERS, true)) {
            $vars[] = [
                'path'  => 'submission.fields.Your field label',
                'label' => 'Submission · any answer, by field label',
                'note'  => 'Replace "Your field label" with the exact label from your form, e.g. {{submission.fields.Start date}}.',
            ];
        }
        // GH #420: a "pick a ..." question's record - its id and details, not just the name.
        if (in_array($trigger, self::SUBMISSION_FIELD_TRIGGERS, true)) {
            $vars[] = [
                'path'  => 'submission.lookups.Your question label.email',
                'label' => 'Submission · the record picked in a lookup question',
                'note'  => 'For a "pick a ..." question, the record that was picked: {{submission.lookups.Who is it for.email}}. Every lookup has .id and .label; a person also has .email, .username, .employee_id, .job_title, .department, .office, .phone and .mobile; a company .ticket_code, .external_ref and .tax_id; an asset .hostname, .asset_tag and .service_tag.',
            ];
        }

        return $vars;
    }

    /**
     * Merge-code prefixes that are open-ended for this trigger — anything
     * beneath them is valid even though it can't be listed up front.
     *
     * The editor uses this so its unknown-variable warning doesn't cry wolf
     * over a legitimate {{submission.fields.Start date}}.
     *
     * @param string $trigger  the trigger event key, e.g. 'form.submitted'
     */
    public static function variablePrefixes(string $trigger): array
    {
        // Available on every trigger: what an earlier action produced depends on
        // which actions the author chose, not on what fired the workflow.
        $prefixes = ['last.', 'steps.'];

        if (in_array($trigger, self::SUBMISSION_FIELD_TRIGGERS, true)) {
            $prefixes[] = 'submission.fields.';
            $prefixes[] = 'submission.lookups.';   // GH #420
        }
        // Discussion #304: {{ticket.custom.<field name>}} wherever the trigger carries a ticket.
        if (in_array('ticket.id', self::availableFields($trigger), true)) {
            $prefixes[] = 'ticket.custom.';
        }
        return $prefixes;
    }

    /**
     * Triggers whose payload carries `submission.fields` — the label-keyed map of
     * a form's answers.
     *
     * Open-ended by nature: the keys are whatever the form author called their
     * fields, so they can never be enumerated up front. Both the merge-code hint
     * and the editor's unknown-variable warning read this list, which is why it
     * is one const rather than the same string test written twice.
     */
    private const SUBMISSION_FIELD_TRIGGERS = [
        'form.submitted',
        'catalogue_request.submitted',
        'catalogue_request.approved',
        'catalogue_request.rejected',
        'catalogue_request.cancelled',
        'catalogue_request.step_passed',
    ];

    /**
     * 'ticket.requester_email' → 'Ticket · Requester email'.
     * Derived rather than hand-mapped so it stays correct as the trigger
     * catalogue grows — a hand-written label map would rot immediately.
     *
     * @param string $path  a dotted payload path, e.g. 'ticket.requester_email'
     */
    private static function humaniseFieldPath(string $path): string
    {
        $parts = explode('.', $path);
        return implode(' · ', array_map([self::class, 'humaniseSegment'], $parts));
    }

    /**
     * One dot-path segment as a label: underscores to spaces, a trailing " id" dropped, first letter capitalised ("id" alone becomes "ID").
     *
     * @param string $seg  one segment of a dotted path, e.g. 'requester_email'
     */
    private static function humaniseSegment(string $seg): string
    {
        $s = str_replace('_', ' ', $seg);
        if ($s === 'id') return 'ID';
        // A trailing "id" is noise in a label ("Status id" → "Status") — but
        // only when something precedes it, or "ticket.id" would blank out.
        $s = preg_replace('/\s+id$/', '', $s);
        return ucfirst(trim($s));
    }

    /** The condition operators the editor offers, as operator key => label; evaluateOperator() implements each one. */
    public static function availableOperators(): array
    {
        return [
            'equals'       => 'equals',
            'not_equals'   => 'does not equal',
            'in'           => 'is one of',          // OR across a list of values
            'not_in'       => 'is not one of',
            'contains'     => 'contains',
            'not_contains' => 'does not contain',
            'gt'           => 'greater than',
            'lt'           => 'less than',
            'is_empty'     => 'is empty',
            'is_not_empty' => 'is not empty',
        ];
    }

    /**
     * Lookup-table map for normalised id fields. When a condition is built
     * against one of these field paths, the editor offers a dropdown / multi-
     * select of real values from the joined table instead of asking the
     * user to type opaque ids. Each entry: which table to read, which
     * column holds the human-readable label, and optional `where` / `order`
     * for sensible defaults (active-only, sorted).
     *
     * Tables are interpolated into a SELECT statement — the map is a code-
     * level const so there's no untrusted input here, but if you ever expose
     * a mechanism to add entries dynamically, switch to a whitelist instead
     * of string concatenation.
     */
    private const FIELD_LOOKUP_TABLES = [
        // No is_active on target_mailboxes — a mailbox is configured or it is not.
        'email.mailbox_id'           => ['table' => 'target_mailboxes',  'label_col' => 'name',      'order' => 'name'],
        // Forms. Missing until #95, which made "only for THIS form" impossible to
        // express: fieldType() reads form.id as a lookup (it ends in _id), so the
        // editor drew a tick-list of values — and with no entry here there were no
        // values, leaving a control that cannot be filled in and a condition that
        // cannot be built. Scoping a form rule to one form is most of the point of
        // having one, so this was not a cosmetic gap.
        // LEAVES ONLY: editing a form forks it into a new row, and the frozen old
        // versions keep their titles, so listing every row would offer the same
        // form name six times with no way to tell which is current.
        'form.id'                    => [
            'table'     => 'forms',
            'label_col' => 'title',
            'where'     => 'is_active = 1 AND id NOT IN (SELECT parent_form_id FROM forms WHERE parent_form_id IS NOT NULL)',
            'order'     => 'title',
        ],
        'ticket.priority_id'         => ['table' => 'ticket_priorities', 'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name', 'company' => true],
        'ticket.status_id'           => ['table' => 'ticket_statuses',   'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'ticket.department_id'       => ['table' => 'departments',       'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'name'],
        'ticket.type_id'             => ['table' => 'ticket_types',      'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'name'],
        'ticket.assigned_analyst_id' => ['table' => 'analysts',          'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        // #1566. No WHERE on purpose: every team, retired ones too, because a
        // condition may need to match a ticket still sitting in a retired team.
        // ⚠️ NO 'where' KEY AT ALL. availableValuesForField() tests isset(), not
        // emptiness, so 'where' => '' builds "... WHERE ORDER BY ..." — invalid
        // SQL, swallowed by the catch, and the dropdown silently comes back
        // empty. To leave retired teams out, add a real 'where', never an empty one.
        'ticket.assigned_team_id'    => ['table' => 'teams',             'label_col' => 'name',      'order' => 'display_order, name'],
        'ticket.created_by'          => ['table' => 'analysts',          'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        // Registry gaps closed alongside the _name merge codes: owner and origin
        // were the only ticket lookup fields with no entry here, so they had no
        // condition dropdown (free-text id box) AND no readable name twin.
        'ticket.owner_id'            => ['table' => 'analysts',          'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        'ticket.origin_id'           => ['table' => 'ticket_origins',    'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'old_status_id'              => ['table' => 'ticket_statuses',   'label_col' => 'name',      'order' => 'display_order, name'],
        'new_status_id'              => ['table' => 'ticket_statuses',   'label_col' => 'name',      'order' => 'display_order, name'],
        'old_priority_id'            => ['table' => 'ticket_priorities', 'label_col' => 'name',      'order' => 'display_order, name', 'company' => true],
        'new_priority_id'            => ['table' => 'ticket_priorities', 'label_col' => 'name',      'order' => 'display_order, name', 'company' => true],
        'analyst_id'                 => ['table' => 'analysts',          'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        'team_id'                    => ['table' => 'teams',             'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'name'],
        'task.priority_id'           => ['table' => 'task_priorities',   'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'task.status_id'             => ['table' => 'task_statuses',     'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'purchase_order.status_id'   => ['table' => 'purchase_order_statuses', 'label_col' => 'name', 'where' => 'is_active = 1', 'order' => 'display_order, name'],   // 7.0.0
        'shipment.state_id'          => ['table' => 'logistics_states', 'label_col' => 'name', 'where' => 'is_active = 1', 'order' => 'display_order, name'],   // #554
        // External tracker connections (#949). Not a ticket field — it exists
        // only to feed the escalate action's dropdown, which is why it has no
        // counterpart in the trigger payload.
        'integration.connection_id'  => ['table' => 'integration_connections', 'label_col' => 'name', 'where' => 'is_active = 1', 'order' => 'name'],
        'task.assignee_id'           => ['table' => 'analysts',          'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        // ⚠️ 'form.id' was HERE, reading a column called `name`. The forms table
        // has `title`, so the query threw, availableValuesForField() caught it and
        // returned null, and the editor drew an empty tick-list — indistinguishable
        // from having no entry at all. The corrected version is at the top of this
        // map. A duplicate key here would have won (last one wins in an array
        // literal) and silently reinstated the fault.
        'approver.id'                => ['table' => 'analysts',          'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        'change.status_id'           => ['table' => 'change_statuses',   'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'change.priority_id'         => ['table' => 'change_priorities', 'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'change.type_id'             => ['table' => 'change_types',      'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'change.assigned_to_id'      => ['table' => 'analysts',          'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        'problem.status_id'          => ['table' => 'problem_statuses',  'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'problem.priority_id'        => ['table' => 'problem_priorities','label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'problem.assigned_analyst_id' => ['table' => 'analysts',         'label_col' => 'full_name', 'where' => 'is_active = 1', 'order' => 'full_name'],
        'object.class_id'            => ['table' => 'cmdb_classes',      'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'name'],
        'checklist.template_id'      => ['table' => 'checklist_templates', 'label_col' => 'title', 'extra_cols' => ['category', 'keywords', 'description'], 'where' => "is_active = 1 AND (scope IN ('ticket','both') OR scope IS NULL)", 'order' => 'category, title'],   // a tasks-only checklist cannot go on a ticket
        // GH #209. The event's company, for conditions and {{company.name}}.
        'company.id'                 => ['table' => 'tenants',           'label_col' => 'name',      'order' => 'name'],
        // GH #209, for the Set category action. Labelled with the full path by
        // availableValuesForField(), because "Printer" alone is ambiguous the
        // moment two roots have one.
        'ticket.category_id'         => ['table' => 'ticket_categories', 'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        // GH #298 follow-up (5.1.0): ticket.category_changed's own two ids. As lookups they get
        // a category pick-list in the editor (they were bare number boxes), the subcategory
        // rule in conditions, and {{old_category_name}} / {{new_category_name}}.
        'old_category_id'            => ['table' => 'ticket_categories', 'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
        'new_category_id'            => ['table' => 'ticket_categories', 'label_col' => 'name',      'where' => 'is_active = 1', 'order' => 'display_order, name'],
    ];

    /** Condition fields that hold a ticket category id - one pick-list and one matching rule for all three. */
    private const CATEGORY_FIELDS = ['ticket.category_id', 'old_category_id', 'new_category_id'];

    /**
     * Field-type catalogue for the non-lookup fields. Drives which operators
     * the editor offers per field. Lookups are detected via FIELD_LOOKUP_TABLES
     * and always considered type 'lookup' — they don't need an entry here.
     *
     * 'numeric' fields offer equals/not_equals/in/not_in/gt/lt/is_empty/is_not_empty
     *     (no contains — substring search on a number is meaningless).
     * 'text' fields offer equals/not_equals/in/not_in/contains/not_contains/
     *     is_empty/is_not_empty (no gt/lt — lexicographic string comparison
     *     is a footgun for users who'd expect numeric ordering).
     */
    private const FIELD_TYPES = [
        'ticket.id'              => 'numeric',
        'ticket.subject'         => 'text',
        'ticket.requester_email' => 'text',
        'waiting.days'           => 'numeric',   // GH #504
        'notice.days_before'     => 'numeric',   // GH #570
        'notice.days_left'       => 'numeric',
        'notice.decision'        => 'text',
        'notice.term_type'       => 'text',
        'waiting.actual'         => 'numeric',
        'form.name'              => 'text',
        'submission.id'          => 'numeric',
        'submission.email'       => 'text',
        'task.id'                => 'numeric',
        'task.ticket_id'         => 'numeric',   // GH #274
        'task.title'             => 'text',
        'change.id'              => 'numeric',
        'change.title'           => 'text',
        'change.risk'            => 'text',
        'round.route'            => 'text',      // cab | approver | manual | override | pre_authorised (#180)
        'round.no'               => 'numeric',
        'reason'                 => 'text',
        'problem.id'             => 'numeric',
        'problem.problem_number' => 'text',
        'problem.title'          => 'text',
        'problem.is_known_error' => 'numeric',
        'problem.company_id'     => 'numeric',
        'asset.id'               => 'numeric',
        'asset.hostname'         => 'text',
        'user.id'                => 'numeric',
        'user.name'              => 'text',
        'object.id'              => 'numeric',
        'object.name'            => 'text',
        'object.is_planned'      => 'numeric',
        'article.id'             => 'numeric',
        'article.title'          => 'text',
    ];

    /**
     * Resolve the type of a field path. Lookup fields always win; explicit
     * entries in FIELD_TYPES take the next precedence; the default is a
     * mild convention — anything ending in `.id` is treated as numeric,
     * everything else as text. New fields added to availableFields() get
     * a sensible default without needing an explicit FIELD_TYPES entry,
     * but it's the explicit entry that's authoritative.
     *
     * @param string $fieldPath  a condition field's dotted path, e.g. 'ticket.priority_id'
     */
    public static function fieldType(string $fieldPath): string
    {
        if (isset(self::FIELD_LOOKUP_TABLES[$fieldPath])) return 'lookup';
        if (isset(self::FIELD_TYPES[$fieldPath]))         return self::FIELD_TYPES[$fieldPath];
        // Convention fallback.
        if (preg_match('/(^|\.)id$/', $fieldPath))         return 'numeric';
        return 'text';
    }

    /**
     * Operator slugs valid for a given field type. The full catalogue lives
     * in availableOperators(); this is the per-type subset. Drives which
     * operators the editor shows once the user picks a field. Lookup fields
     * are handled by the editor with their own friendly relabelling (is /
     * is not / is empty / is not empty mapping to in / not_in / is_empty /
     * is_not_empty), so we just return the underlying slugs here.
     *
     * @param string $type  'lookup', 'numeric' or 'text' (from fieldType()); anything else is treated as text
     */
    public static function operatorsForFieldType(string $type): array
    {
        switch ($type) {
            case 'lookup':
                return ['in', 'not_in', 'is_empty', 'is_not_empty'];
            case 'numeric':
                return ['equals', 'not_equals', 'in', 'not_in', 'gt', 'lt', 'is_empty', 'is_not_empty'];
            case 'text':
            default:
                return ['equals', 'not_equals', 'in', 'not_in', 'contains', 'not_contains', 'is_empty', 'is_not_empty'];
        }
    }

    /**
     * For a normalised id field, return the list of selectable {id, label}
     * pairs from the joined table. Returns null for free-text fields (the
     * editor falls back to a plain text input in that case). Returns null
     * defensively if the lookup table doesn't exist (older installs that
     * haven't migrated yet) so the editor still works.
     *
     * @param string $fieldPath  a condition field's dotted path; only keys of FIELD_LOOKUP_TABLES give values
     */
    public static function availableValuesForField(string $fieldPath): ?array
    {
        if (!isset(self::FIELD_LOOKUP_TABLES[$fieldPath])) return null;
        $spec = self::FIELD_LOOKUP_TABLES[$fieldPath];
        if (in_array($fieldPath, self::CATEGORY_FIELDS, true)) return self::categoryLookupValues();
        try {
            $conn = connectToDatabase();
            $where = isset($spec['where']) ? ' WHERE ' . $spec['where'] : '';
            $order = isset($spec['order']) ? ' ORDER BY ' . $spec['order'] : '';
            // 'company': a per-company list, where a company's own row is labelled with its company's name,
            // so a shared workflow's author can tell Acme's "P1" from Globex's.
            // Not before Database Verification adds ticket_priorities.tenant_id (ticketPriorityTenancyReady()).
            require_once dirname(__DIR__, 2) . '/includes/ticket_priorities.php';
            $byCompany = !empty($spec['company']) && ticketPriorityPerCompany($conn);
            $sql = sprintf(
                'SELECT id AS id, %s AS label%s FROM `%s`%s%s',
                $spec['label_col'],
                $byCompany ? ', tenant_id' : '',
                $spec['table'],
                $where,
                $order
            );
            $stmt = $conn->query($sql);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // Stringify ids so the editor's form values (always strings)
            // compare cleanly without type juggling.
            return array_map(
                fn($r) => ['id' => (string)$r['id'], 'label' => (string)$r['label']
                    . ($byCompany && $r['tenant_id'] !== null ? ' (' . workflowCompanyName($conn, (int)$r['tenant_id']) . ')' : '')],
                $rows
            );
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Every active ticket category as {id, label}, labelled with its full path and,
     * for a company's own category, that company's name - so a shared workflow's
     * author can tell Acme's "Hardware → Printer" from Globex's.
     */
    private static function categoryLookupValues(): ?array
    {
        try {
            $conn = connectToDatabase();
            require_once dirname(__DIR__, 2) . '/includes/ticket_categories.php';
            $multi = isMultiTenant($conn);
            $out = [];
            foreach (ticketCategoriesResolved($conn, null, ['activeOnly' => true]) as $c) {
                $label = $c['path_label'];
                if ($multi && $c['tenant_id'] !== null) $label .= ' (' . workflowCompanyName($conn, (int)$c['tenant_id']) . ')';
                $out[] = ['id' => (string)$c['id'], 'label' => $label];
            }
            usort($out, fn($a, $b) => strcasecmp($a['label'], $b['label']));
            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Action handlers available to the engine. Each entry's `args` is the
     * editor UI spec, NOT just a name → type map — it drives the per-action
     * form the user sees when they pick an action from the dropdown, so the
     * editor never has to know about specific action types.
     *
     * Per-arg fields:
     *   - type:          'text' / 'textarea' / 'numeric' / 'bool' / 'lookup'
     *   - label:         human-readable label shown above the input
     *   - required:      whether the engine throws if missing (default false)
     *   - default:       pre-fill value when the action is first added
     *   - supports_vars: arg can reference payload data via {{path.to.field}}
     *                    (drives an inline hint in the UI; the engine
     *                    interpolates these via renderTemplate())
     *   - lookup:        for type='lookup', names a lookup source
     *                    (`ticket_status`, `ticket_priority`, `analyst`,
     *                    `department`, `ticket_type`, `task_status`,
     *                    `task_priority`) — values listed in
     *                    ACTION_ARG_LOOKUPS below
     */
    public static function availableActions(): array
    {
        // The webhook Format dropdown is generated from the message-format
        // registry, so an admin-added format (Google Chat, Mattermost…) shows up
        // without touching this file. `custom` and `full` are the two structural
        // modes that stay in code — they don't wrap a message.
        $messageFormatKeys = array_keys(self::webhookFormats());
        $formatOptions = [
            ['value' => 'custom', 'label' => 'Custom (raw JSON body)'],
            ['value' => 'full',   'label' => 'Full record (whole object as JSON)'],
        ];
        foreach (self::webhookFormats() as $key => $fmt) {
            $formatOptions[] = ['value' => $key, 'label' => $fmt['label']];
        }

        $ticketIdArg = [
            'type'          => 'text',
            'label'         => 'Ticket ID',
            'default'       => '{{ticket.id}}',
            'supports_vars' => true,
            'required'      => true,
        ];
        $taskIdArg = [   // GH #274
            'type'          => 'text',
            'label'         => 'Task ID',
            'default'       => '{{task.id}}',
            'supports_vars' => true,
            'required'      => true,
        ];
        $actions = [
            'log_message' => [
                'label'       => 'Log a message',
                'description' => 'Write a message into this workflow\'s execution log. Useful as a placeholder while you scaffold a rule and as a test for the engine itself.',
                'args'        => [
                    'message' => ['type' => 'textarea', 'label' => 'Message', 'required' => true, 'supports_vars' => true],
                ],
            ],
            'set_ticket_status' => [
                'label'       => 'Set ticket status',
                'description' => 'Change a ticket\'s status. Mirrors picking from the Status dropdown — automatically sets / clears the closed timestamp.',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                    'status_id' => ['type' => 'lookup', 'label' => 'New status', 'lookup' => 'ticket_status', 'required' => true],
                ],
            ],
            'set_ticket_priority' => [
                'label'       => 'Set ticket priority',
                'description' => 'Change a ticket\'s priority.',
                'args'        => [
                    'ticket_id'   => $ticketIdArg,
                    'priority_id' => ['type' => 'lookup', 'label' => 'New priority', 'lookup' => 'ticket_priority', 'required' => true],
                ],
            ],
            // Discussion #568: set the origin, for example from a rule on the subject or the mailbox.
            'set_ticket_origin' => [
                'label'       => 'Set ticket origin',
                'description' => 'Change a ticket\'s origin (how it reached you) - an origin of the ticket\'s own company or a shared one.',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                    'origin_id' => ['type' => 'lookup', 'label' => 'New origin', 'lookup' => 'ticket_origin', 'required' => true],
                ],
            ],
            'assign_ticket' => [
                'label'       => 'Assign ticket to analyst',
                'description' => 'Set a ticket\'s owner / assignee. Use the round-robin or load-balancing logic elsewhere — this just assigns to the chosen analyst.',
                'args'        => [
                    'ticket_id'  => $ticketIdArg,
                    'analyst_id' => ['type' => 'lookup', 'label' => 'Assign to', 'lookup' => 'analyst', 'required' => true],
                ],
            ],
            // GH #209. The queue, the department and the category - the three a
            // triage rule most often sets. All three go through
            // TicketsService::updateTicket(), so they are audited, fire the same
            // events, and keep the same rules as a change made on screen.
            // GH #560: the two "if it is empty" rules from #560, without naming a person or team.
            'assign_ticket_replier' => [
                'label'       => 'Assign ticket to the analyst who replied',
                'description' => 'Assign the ticket to the analyst whose reply started this run. Use it with the trigger "An analyst replied to a ticket", usually with the condition "Assigned analyst is empty".',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                ],
            ],
            'assign_ticket_department_team' => [
                'label'       => 'Assign ticket to its department\'s default team',
                'description' => 'Put the ticket in the default team of its department (Tickets -> Settings -> Departments). A department with no default team leaves the team as it is.',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                ],
            ],
            // GH #560 Part C: the same snooze as the right-click menu.
            'snooze_ticket' => [
                'label'       => 'Snooze ticket',
                'description' => 'Hide the ticket from the queue, as the right-click Snooze does. A reply from the requester always wakes it.',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                    'mode'      => ['type' => 'select', 'label' => 'Until', 'new_default' => 'until_reply', 'options' => [
                        ['value' => 'until_reply', 'label' => 'The requester replies (or the most days below)'],
                        ['value' => 'days',        'label' => 'A number of days have passed'],
                    ]],
                    'days'      => ['type' => 'text', 'label' => 'Days (at most, for "the requester replies")', 'default' => '14', 'supports_vars' => true],
                ],
            ],
            'assign_ticket_team' => [
                'label'       => 'Assign ticket to team',
                'description' => 'Put the ticket in a team\'s queue. The person it is assigned to stays as it is.',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                    'team_id'   => ['type' => 'lookup', 'label' => 'Team', 'lookup' => 'team', 'required' => true],
                ],
            ],
            'set_ticket_department' => [
                'label'       => 'Set ticket department',
                'description' => 'Change the ticket\'s department. A confidential department makes the ticket confidential, as it does on screen.',
                'args'        => [
                    'ticket_id'     => $ticketIdArg,
                    'department_id' => ['type' => 'lookup', 'label' => 'Department', 'lookup' => 'department', 'required' => true],
                ],
            ],
            'set_ticket_category' => [
                'label'       => 'Set ticket category',
                'description' => 'Change the ticket\'s category. It must be one the ticket\'s company uses and, when the category belongs to a ticket type, the ticket must be that type - otherwise the step fails and says why.',
                'args'        => [
                    'ticket_id'   => $ticketIdArg,
                    'category_id' => ['type' => 'lookup', 'label' => 'Category', 'lookup' => 'ticket_category', 'required' => true],
                ],
            ],
            // GH #230. For a type that changes later in a ticket's life; the type a
            // ticket is BORN with is the type rules' job (Tickets -> Settings -> Ticket
            // types), because the number is made then. The number is not changed.
            'set_ticket_type' => [
                'label'       => 'Set ticket type',
                'description' => 'Change the ticket\'s type. It must be one the ticket\'s company uses. The ticket number stays as it is, and a category that belongs to another type is cleared, as on screen.',
                'args'        => [
                    'ticket_id'      => $ticketIdArg,
                    'ticket_type_id' => ['type' => 'lookup', 'label' => 'Ticket type', 'lookup' => 'ticket_type', 'required' => true],
                ],
            ],
            // GH #278. The custom fields (Tickets -> Settings -> Custom fields) - the
            // built-in ones already have an action each. The value takes {{merge codes}},
            // so a field can be worked out from others; it is checked by the field's type
            // exactly as on screen and through the API (TicketFieldsService::validate()).
            'set_ticket_field' => [
                'label'       => 'Set a ticket field',
                'description' => 'Set one of the ticket\'s custom fields. The value can use {{merge codes}}, so a field can be filled from other fields or from an earlier step; it is checked by the field\'s type, as on screen. Leave the value empty to clear the field. The field must be one this ticket has - for its company and type - or the step fails and says so.',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                    'field_key' => ['type' => 'lookup', 'label' => 'Field', 'lookup' => 'ticket_custom_field', 'required' => true],
                    'value'     => ['type' => 'text', 'label' => 'Value', 'supports_vars' => true],
                ],
            ],
            'add_ticket_note' => [
                'label'       => 'Add a note to the ticket',
                'description' => 'Add a note to the ticket. "A note on the ticket" writes a real note in its Notes, shown as written by System - internal unless you share it with the requester. "History only" writes it to the ticket\'s history instead, as this action always did. It never emails anyone.',
                'args'        => [
                    'ticket_id' => $ticketIdArg,
                    'note'      => ['type' => 'textarea', 'label' => 'Note', 'required' => true, 'supports_vars' => true],
                    // GH #268. The EMPTY value is "History only": a workflow saved before
                    // this option existed has no value and must keep doing exactly what it
                    // did. new_default (not default) applies only when the action is first
                    // added - `default` is also seeded into existing actions when their
                    // panel is opened, which would flip a saved workflow on its next save.
                    'write_to'  => ['type' => 'select', 'label' => 'Write it as', 'new_default' => 'note', 'options' => [
                        ['value' => '',     'label' => 'History only (as before)'],
                        ['value' => 'note', 'label' => 'A note on the ticket'],
                    ]],
                    'shared'    => ['type' => 'bool', 'label' => 'Share the note with the requester (shows on their portal)', 'default' => false],
                ],
            ],
            'send_email' => [
                'label'       => 'Send an email',
                'description' => 'Send an email. With a ticket it goes from that ticket\'s mailbox and a reply threads back onto it; without one, choose the mailbox to send from — which is how a form acknowledges a submission before any ticket exists. The body is plain-text-with-newlines or HTML; both work. A confidential ticket is only emailed to its requester or to analysts; any other address is skipped, and the run says so.',
                'args'        => [
                    'ticket_id'  => $ticketIdArg,
                    'mailbox_id' => ['type' => 'lookup', 'label' => 'Send from (needed when there is no ticket)', 'lookup' => 'mailbox'],
                    'to'         => ['type' => 'text', 'label' => 'To (blank = ticket requester, or only the team when one is chosen below)', 'supports_vars' => true],
                    // GH #502: the members of a team - the ticket's, or one chosen here. Empty =
                    // no team, which is every action saved before this existed.
                    'team_mode'  => ['type' => 'select', 'label' => 'Also send to a team', 'options' => [
                        ['value' => '',       'label' => 'No team'],
                        ['value' => 'ticket', 'label' => 'The members of the ticket\'s team'],
                        ['value' => 'team',   'label' => 'The members of the team chosen below'],
                    ]],
                    'team_id'    => ['type' => 'lookup', 'label' => 'Team (for "the team chosen below")', 'lookup' => 'team'],
                    // Where opinions differ: one email everyone sees (replies stay in one thread)
                    // or a separate copy each (nobody sees who else got it).
                    'team_send'  => ['type' => 'select', 'label' => 'Send the team', 'options' => [
                        ['value' => '',     'label' => 'One email to everyone'],
                        ['value' => 'each', 'label' => 'A separate email to each person'],
                    ]],
                    'subject'    => ['type' => 'text', 'label' => 'Subject', 'required' => true, 'supports_vars' => true],
                    'body'       => ['type' => 'textarea', 'label' => 'Body', 'required' => true, 'supports_vars' => true],
                ],
            ],
            'create_task' => [
                'label'       => 'Create a task',
                'description' => 'Spawn a task. If a ticket or a contract is in scope it\'s linked automatically.',
                'args'        => [
                    'title'       => ['type' => 'text', 'label' => 'Title', 'required' => true, 'supports_vars' => true],
                    'description' => ['type' => 'textarea', 'label' => 'Description', 'supports_vars' => true],
                    // GH #570: e.g. {{notice.deadline}} - a decision task due on the last day to give notice.
                    'due_date'    => ['type' => 'text', 'label' => 'Due date (YYYY-MM-DD, blank = none)', 'supports_vars' => true],
                    'status_id'   => ['type' => 'lookup', 'label' => 'Status (blank = default)', 'lookup' => 'task_status'],
                    'priority_id' => ['type' => 'lookup', 'label' => 'Priority (blank = default)', 'lookup' => 'task_priority'],
                    'assignee_id' => ['type' => 'lookup', 'label' => 'Assign to', 'lookup' => 'analyst'],
                    'ticket_id'   => ['type' => 'text', 'label' => 'Linked ticket ID', 'default' => '{{ticket.id}}', 'supports_vars' => true],
                ],
            ],
            'create_ticket' => [
                'label'       => 'Create a ticket',
                'description' => 'Create a new ticket. Useful for fan-out workflows like "new starter form → IT + HR + Facilities tickets".',
                'args'        => [
                    'subject'             => ['type' => 'text', 'label' => 'Subject', 'required' => true, 'supports_vars' => true],
                    'body'                => ['type' => 'textarea', 'label' => 'Body', 'supports_vars' => true],
                    'priority_id'         => ['type' => 'lookup', 'label' => 'Priority', 'lookup' => 'ticket_priority'],
                    // #624: a form's "what happens next" only - the priority comes from the answer to one
                    // of its own choice questions, each answer mapped to a priority. An answer that is
                    // blank or not mapped keeps Priority above (or the default). The Workflows canvas has
                    // no form to read, so it hides both (forms_only), as for requester_question.
                    'priority_question'   => ['type' => 'lookup', 'label' => 'Priority from the answer to', 'lookup' => 'form_choice_question', 'forms_only' => true],
                    'priority_map'        => ['type' => 'answer_map', 'label' => 'The priority each answer gives', 'lookup' => 'ticket_priority', 'question_arg' => 'priority_question', 'forms_only' => true],
                    'department_id'       => ['type' => 'lookup', 'label' => 'Department', 'lookup' => 'department'],
                    'type_id'             => ['type' => 'lookup', 'label' => 'Ticket type', 'lookup' => 'ticket_type'],
                    // #1566. Sits above 'Assign to' because it is the coarser
                    // choice: which queue owns it, before who is doing it. A rule
                    // can drop work into a queue without naming somebody who may
                    // be on holiday. Empty on an install with no teams.
                    'assigned_team_id'    => ['type' => 'lookup', 'label' => 'Assign to team', 'lookup' => 'team'],
                    'assigned_analyst_id' => ['type' => 'lookup', 'label' => 'Assign to', 'lookup' => 'analyst'],
                    // GH #216. Without a mailbox a ticket cannot be emailed at all -
                    // not by a later "Send an email", not by an analyst's Reply.
                    'mailbox_id'          => ['type' => 'lookup', 'label' => 'Mailbox (replies go from it; blank = the mailbox of the ticket that fired the rule)', 'lookup' => 'mailbox'],
                    // GH #420: a form's "what happens next" only - the person picked in one of
                    // its own "pick a person" questions becomes the requester. The forms editor
                    // fills the list from the form being edited; the Workflows canvas has no form
                    // to read, so it hides the arg (forms_only) and offers
                    // {{submission.lookups.<question>.email}} for Requester email instead.
                    'requester_question'  => ['type' => 'lookup', 'label' => 'Requester is the person picked in', 'lookup' => 'form_person_question', 'forms_only' => true],
                    'from_email'          => ['type' => 'text', 'label' => 'Requester email', 'default' => '{{ticket.requester_email}}', 'supports_vars' => true],
                    'from_name'           => ['type' => 'text', 'label' => 'Requester name', 'supports_vars' => true],
                    // Discussion #304: the ordinary ticket link, made by the workflow.
                    'as_child'            => ['type' => 'bool', 'label' => 'Link it to this ticket as a child (the ticket that ran this workflow)', 'default' => false],
                ],
            ],
            // Projects intake (3.3.0) - includes/projects/intake.php. A form's
            // answers fill what is left blank: the summary becomes the answers.
            'create_project' => [
                'label'       => 'Create a project proposal',
                'description' => 'Create a proposed project - from a form, a "propose a project" request. When Projects - Settings says proposals need approval it waits for an approver before it can start. The company is the requester\'s; left blank, the name is the form and who sent it, and the summary is their answers.',
                'args'        => [
                    'name'              => ['type' => 'text', 'label' => 'Project name (blank = the form and who sent it)', 'supports_vars' => true],
                    'summary'           => ['type' => 'textarea', 'label' => 'Summary (blank = the answers)', 'supports_vars' => true],
                    'business_case'     => ['type' => 'textarea', 'label' => 'Why it is needed (business case)', 'supports_vars' => true],
                    'estimated_cost'    => ['type' => 'text', 'label' => 'Estimated cost', 'supports_vars' => true],
                    'estimated_benefit' => ['type' => 'textarea', 'label' => 'Expected benefit', 'supports_vars' => true],
                    'target_end_date'   => ['type' => 'text', 'label' => 'Wanted by (YYYY-MM-DD)', 'supports_vars' => true],
                    'methodology'       => ['type' => 'select', 'label' => 'How it is run', 'options' => [
                        ['value' => '', 'label' => 'The default (Projects - Settings)'], ['value' => 'simple', 'label' => 'Simple'], ['value' => 'staged', 'label' => 'Staged'], ['value' => 'agile', 'label' => 'Agile']]],
                    'priority'          => ['type' => 'select', 'label' => 'Priority', 'options' => [
                        ['value' => '', 'label' => 'Medium (the default)'], ['value' => 'low', 'label' => 'Low'], ['value' => 'medium', 'label' => 'Medium'], ['value' => 'high', 'label' => 'High'], ['value' => 'critical', 'label' => 'Critical']]],
                    'owner_analyst_id'  => ['type' => 'lookup', 'label' => 'Project manager (blank = decided later)', 'lookup' => 'analyst'],
                ],
            ],
            // Starters & leavers (4.6.0) - StartersService::openFromSubmission(). Put on a
            // form's "on submit" or "on approval" list: the manager's request opens the case.
            'open_jml_case' => [
                'label'       => 'Open a Starters & leavers case',
                'description' => 'Open a starter, mover or leaver case from a form - a manager\'s "new starter" request. Anything left blank is read from the answers: the name from a question called "Name", the email from the first email question, the date from the first date question, the job title from "Job title" or "Role". The template is the one chosen here, or the first template using this form whose rule the answers meet. Its steps become tasks, and only the steps whose "only if" the answers meet.',
                'args'        => [
                    'kind'             => ['type' => 'select', 'label' => 'What is happening', 'required' => true, 'options' => [
                        ['value' => 'starter', 'label' => 'Someone joining (starter)'], ['value' => 'mover', 'label' => 'A move (mover)'], ['value' => 'leaver', 'label' => 'Someone leaving (leaver)']], 'default' => 'starter'],
                    'template_id'      => ['type' => 'select', 'label' => 'Template', 'options' => self::jmlTemplateOptions()],
                    'person_name'      => ['type' => 'text', 'label' => 'Name (blank = from the answers)', 'supports_vars' => true],
                    'person_email'     => ['type' => 'text', 'label' => 'Email (blank = from the answers)', 'supports_vars' => true],
                    'effective_date'   => ['type' => 'text', 'label' => 'Date, YYYY-MM-DD (blank = from the answers)', 'supports_vars' => true],
                    'job_title'        => ['type' => 'text', 'label' => 'Job title (blank = from the answers)', 'supports_vars' => true],
                    'owner_analyst_id' => ['type' => 'lookup', 'label' => 'Owner (blank = nobody yet)', 'lookup' => 'analyst'],
                ],
            ],
            'send_webhook' => [
                'label'       => 'Send a webhook',
                'description' => 'POST a message to an external URL when this rule fires — the universal way to push events into Slack, Teams, Discord, PagerDuty, Zapier/Make, or any system that accepts an incoming webhook. Pick a preset for the common chat tools, choose "Full record" to send the entire object (the same JSON as the REST API), or choose "Custom (raw JSON)" and write the exact payload the target expects. Delivery is queued and sent by a background worker with automatic retries, so a slow or dead endpoint never delays anything — track every send under System > Webhooks queue.',
                'args'        => [
                    'preset' => [
                        'type'    => 'select',
                        'label'   => 'Format',
                        // Built from the registry, so a format an admin adds under
                        // Workflows → Settings appears here with no code change.
                        'options' => $formatOptions,
                        'default' => 'custom',
                    ],
                    'url'     => ['type' => 'text', 'label' => 'Webhook URL', 'required' => true, 'supports_vars' => true],
                    // Shown for every message-wrapping format — including new ones.
                    'message' => ['type' => 'textarea', 'label' => 'Message', 'supports_vars' => true, 'show_when' => ['preset' => $messageFormatKeys]],
                    'body'    => ['type' => 'textarea', 'label' => 'Raw JSON body', 'supports_vars' => true, 'show_when' => ['preset' => ['custom']], 'default' => "{\n  \"event\": \"{{event}}\",\n  \"ticket_id\": \"{{ticket.id}}\",\n  \"subject\": \"{{ticket.subject}}\"\n}"],
                    'secret'  => ['type' => 'text', 'label' => 'Signing secret (optional)', 'supports_vars' => false],
                ],
            ],

            // --- External issue trackers (#949) ---------------------------------
            // Escalation is a workflow action rather than code in the tickets
            // module, so "when a ticket becomes type Bug, raise it in Jira" is a
            // rule someone writes rather than a feature we ship. The triggers,
            // conditions, variables, dry run and audit trail all already exist.
            'escalate_to_tracker' => [
                'label'       => 'Escalate to issue tracker',
                'description' => 'Raise an issue in an external tracker (Jira, Azure DevOps) from this ticket and remember the link, so its status shows on the ticket. Configure connections under System → Integrations.',
                'args'        => [
                    'connection_id' => ['type' => 'lookup', 'label' => 'Tracker connection', 'lookup' => 'integration_connection', 'required' => true],
                    // ⚠️ Project and issue type are TEXT, not dropdowns, on purpose.
                    // Their valid values depend on which connection was chosen and
                    // have to be fetched from the tracker's API, but the editor
                    // builds every dropdown once at page load — there is no
                    // cascade mechanism.
                    //
                    // Since V3 they are also OPTIONAL: leave them blank and the
                    // connection's mapping decides (System → Integrations →
                    // Mapping), which is the point of routing — a rule should not
                    // have to name a project at all. Anything typed here still
                    // wins, so an existing rule keeps behaving exactly as it did.
                    // ⚠️ "Project", not "Project key" — the two trackers mean
                    // different things by it. Jira wants the KEY (the OPS in
                    // OPS-123); Azure DevOps has no key at all and wants the
                    // project NAME. Labelling it "key" sent a real user hunting
                    // for a short code that does not exist.
                    'project'       => ['type' => 'text', 'label' => 'Project — Jira: the key (OPS). Azure DevOps: the name. Blank = use the connection\'s mapping', 'required' => false, 'supports_vars' => true],
                    // ⚠️ On Azure DevOps the available types depend on the
                    // project's PROCESS: Basic has no Bug at all, so a rule
                    // hard-coding "Bug" fails against a Basic project. Blank
                    // yields a Task, the one type present in every process.
                    'issue_type'    => ['type' => 'text', 'label' => 'Issue type (blank = use the connection\'s mapping)', 'required' => false, 'supports_vars' => true],
                    'summary'       => ['type' => 'text', 'label' => 'Summary', 'required' => true, 'supports_vars' => true, 'default' => '{{ticket.subject}}'],
                    'body'          => ['type' => 'textarea', 'label' => 'Description', 'supports_vars' => true],
                    // Default ON: a status-change trigger can fire repeatedly on
                    // the same ticket, and without this each firing would mint
                    // another duplicate issue for the dev team to close.
                    'skip_if_linked' => ['type' => 'bool', 'label' => 'Skip if this ticket already has an issue on that connection', 'default' => true],
                    'ticket_id'     => $ticketIdArg,
                ],
            ],
            'attach_checklist' => [
                'label'       => 'Attach SOP Checklist(s)',
                'description' => 'Attach one or more SOP checklist templates to the ticket. If an SOP is already attached, it safely skips it.',
                'args'        => [
                    'ticket_id'    => $ticketIdArg,
                    'template_ids' => [
                        'type'     => 'checklist_multiselect',
                        'label'    => 'Checklist Templates',
                        'lookup'   => 'checklist_template',
                        'required' => true,
                    ],
                ],
            ],
            'send_note_to_tracker' => [
                'label'       => 'Send note to issue tracker',
                'description' => 'Post a comment onto the issue this ticket is already linked to. Does nothing if there is no link yet.',
                'args'        => [
                    'note'      => ['type' => 'textarea', 'label' => 'Note', 'required' => true, 'supports_vars' => true],
                    'ticket_id' => $ticketIdArg,
                ],
            ],
            // GH #274. Actions that change a TASK - the task the event is about, by default.
            // Each goes through TasksService, so it obeys the same rules as the screen
            // (a required checklist step or form still stops a task being completed) and
            // fires the same events.
            // 7.0.0 PO stage 2 (discussion #559): act on a purchase order, through
            // PurchaseOrdersService - the same rules as on screen.
            'set_po_status' => [
                'label'       => 'Set purchase order status',
                'description' => 'Move a purchase order to another status, as on screen. Not while it waits for approval (its status follows the approval), nor after approval when Purchase orders -> Settings locks it - the step fails saying why.',
                'args'        => [
                    'po_id'     => ['type' => 'text', 'label' => 'Purchase order ID', 'default' => '{{purchase_order.id}}', 'supports_vars' => true, 'required' => true],
                    'status_id' => ['type' => 'lookup', 'label' => 'New status', 'lookup' => 'po_status', 'required' => true],
                ],
            ],
            // Logistics (#554): move a shipment, through LogisticsService::setState() - the same rules
            // as on screen (no cancelling after dispatch, no closing before receipt...).
            'set_shipment_state' => [
                'label'       => 'Move a shipment to a state',
                'description' => 'Move a shipment to another state, as on screen - for example close it once it is received. The module\'s rules hold: a shipment that has left cannot be cancelled, one cannot close before it is received (and acknowledged, when its purpose needs it) - the step fails saying why.',
                'args'        => [
                    'shipment_id' => ['type' => 'text', 'label' => 'Shipment ID', 'default' => '{{shipment.id}}', 'supports_vars' => true, 'required' => true],
                    'state_id'    => ['type' => 'lookup', 'label' => 'New state', 'lookup' => 'shipment_state', 'required' => true],
                ],
            ],
            'link_po_to_ticket' => [
                'label'       => 'Link a purchase order to a ticket',
                'description' => 'Link a purchase order to a ticket, as Linked records on the PO does - the ticket then shows the PO. The ticket must be in the same company as the run.',
                'args'        => [
                    'po_id'     => ['type' => 'text', 'label' => 'Purchase order ID', 'default' => '{{purchase_order.id}}', 'supports_vars' => true, 'required' => true],
                    'ticket_id' => ['type' => 'text', 'label' => 'Ticket ID', 'default' => '{{ticket.id}}', 'supports_vars' => true, 'required' => true],
                ],
            ],
            'set_task_status' => [
                'label'       => 'Set task status',
                'description' => 'Change a task\'s status. Moving it to a closed status completes it, exactly as on screen: outstanding required checklist steps or forms set to block stop it, and the step fails saying why.',
                'args'        => [
                    'task_id'   => $taskIdArg,
                    'status_id' => ['type' => 'lookup', 'label' => 'New status', 'lookup' => 'task_status', 'required' => true],
                ],
            ],
            'assign_task' => [
                'label'       => 'Assign task to analyst',
                'description' => 'Make an analyst the task\'s owner. They are told as if somebody had assigned it on screen.',
                'args'        => [
                    'task_id'    => $taskIdArg,
                    'analyst_id' => ['type' => 'lookup', 'label' => 'Assign to', 'lookup' => 'analyst', 'required' => true],
                ],
            ],
            'add_task_comment' => [
                'label'       => 'Add a comment to the task',
                'description' => 'Add a comment to the task, shown as written by System. Everybody on the task is told, as for any comment.',
                'args'        => [
                    'task_id' => $taskIdArg,
                    'comment' => ['type' => 'textarea', 'label' => 'Comment', 'required' => true, 'supports_vars' => true],
                ],
            ],
        ];
        // GH #274: on a task trigger, a ticket-id arg starts as the TASK's ticket, so
        // "task done -> note on its ticket" needs nothing typed. The editor applies it to
        // new actions and swaps it when the trigger changes (workflow-editor.js).
        foreach ($actions as &$a) {
            foreach ($a['args'] as &$arg) {
                if (is_array($arg) && ($arg['default'] ?? null) === '{{ticket.id}}') $arg['trigger_defaults'] = ['task.' => '{{task.ticket_id}}'];
            }
            unset($arg);
        }
        unset($a);
        return $actions;
    }

    /**
     * Action-arg lookup sources. Keys are the `lookup` value used in action
     * arg specs; values name an underlying FIELD_LOOKUP_TABLES entry so
     * action args reuse the same {id, label} feed that conditions use,
     * meaning a new lookup field added for conditions is automatically
     * available to actions too.
     */
    private const ACTION_ARG_LOOKUPS = [
        'ticket_status'   => 'ticket.status_id',
        'ticket_priority' => 'ticket.priority_id',
        'ticket_origin'   => 'ticket.origin_id',          // discussion #568
        'analyst'         => 'ticket.assigned_analyst_id',
        'team'            => 'ticket.assigned_team_id',
        'department'      => 'ticket.department_id',
        'ticket_type'     => 'ticket.type_id',
        'ticket_category' => 'ticket.category_id',   // GH #209
        'task_status'     => 'task.status_id',
        'task_priority'   => 'task.priority_id',
        'po_status'       => 'purchase_order.status_id',   // 7.0.0
        'shipment_state'  => 'shipment.state_id',          // #554
        // External issue trackers (#949). availableValuesForField() returns null
        // when the table is absent, so an install that has not run Database
        // Verification gets an empty dropdown rather than a broken editor.
        'integration_connection' => 'integration.connection_id',
        'checklist_template'    => 'checklist.template_id',
        // Only ever an ACTION lookup, never a condition field: nothing dispatches
        // a mailbox id in a payload, so there would be nothing to compare against.
        'mailbox'                => 'email.mailbox_id',
    ];

    /**
     * Resolve a named action-arg lookup to its {id, label} pairs.
     * Returns null for unknown keys — the editor falls back to a text input
     * in that case so the workflow editor never breaks on a stale spec.
     *
     * @param string $key  an action arg's lookup name, a key of ACTION_ARG_LOOKUPS, e.g. 'mailbox'
     */
    public static function availableActionLookup(string $key): ?array
    {
        if ($key === 'ticket_custom_field') return self::ticketCustomFieldLookup();   // GH #278
        if (!isset(self::ACTION_ARG_LOOKUPS[$key])) return null;
        return self::availableValuesForField(self::ACTION_ARG_LOOKUPS[$key]);
    }

    // -----------------------------------------------------------------
    //  Public entry points
    // -----------------------------------------------------------------

    /**
     * Fire all active workflows matching `$event` with the supplied
     * payload. Called from host modules' save flows. Safe to call even
     * if no workflows exist — does nothing in that case.
     *
     * Errors are swallowed (logged into the workflow_executions row but
     * not re-thrown) so a buggy workflow can never break the host module's
     * request.
     *
     * @param string $event  the trigger event key, e.g. 'ticket.created'
     * @param array $payload  the event's data, shaped as availableFields() lists for that trigger
     */
    public static function dispatch(string $event, array $payload): void
    {
        // In-app notifications (discussion #55) subscribe here rather than at the
        // 48 individual call sites. Its own try/catch, and BEFORE the workflow
        // loop, so neither can stop the other: a broken workflow must not cost
        // somebody their notification, and vice versa.
        try {
            require_once __DIR__ . '/../../includes/notifications_router.php';
            notificationsHandleEvent($event, $payload);
        } catch (Throwable $nEx) {
            error_log('[WorkflowEngine::dispatch] notifications: ' . $nEx->getMessage());
        }

        // The search corpus subscribes here for the same reason (discussion #53).
        // Before this, the ONLY thing that ever indexed a ticket was somebody
        // remembering to run scripts/search_backfill.php by hand, so anything
        // raised since the last run was silently unfindable.
        //
        // Its own try/catch, like the notifications above: an index that cannot
        // be written must not cost somebody their ticket.
        try {
            require_once __DIR__ . '/../../includes/search/indexer.php';
            searchIndexHandleEvent($event, $payload);
        } catch (Throwable $sEx) {
            error_log('[WorkflowEngine::dispatch] search index: ' . $sEx->getMessage());
        }

        // Discussion #548: a Starters & leavers case whose last step this was. Here, like the
        // two above, so every way of closing a ticket or task that fires the event counts
        // (the background job catches the ways that fire none), and BEFORE the "Workflows
        // is switched off" return: a template's "mark the case done" is not a workflow.
        if ($event === 'ticket.status_changed' || $event === 'task.status_changed' || $event === 'task.completed') {
            try {
                require_once __DIR__ . '/../../includes/starters/service.php';
                StartersService::stepEvent(connectToDatabase(), $event, $payload);
            } catch (Throwable $jEx) {
                error_log('[WorkflowEngine::dispatch] starters finished: ' . $jEx->getMessage());
            }
        }

        try {
            $conn = connectToDatabase();
            // GH #217. Nothing runs while Workflows, or the module the event belongs
            // to, is switched off for the install. Below the notifications and the
            // search index on purpose: those are not workflows.
            if (self::moduleOffFor($conn, $event) !== null) return;
            $payload = self::withTicketCategory($conn, $event, $payload);   // GH #298
            // GH #209. Shared workflows run for every event; a company's own only
            // for that company's. An event that belongs to no company (a supplier
            // saved, a status renamed) runs the shared ones only. Nothing to work
            // out on a single-company install or before Database Verification.
            $sql  = "SELECT * FROM workflows WHERE trigger_event = ? AND is_active = 1";
            $args = [$event];
            $ordered = self::runOrderReady($conn);
            if (workflowTenancyActive($conn)) {
                $eventTenant = workflowEventTenantId($conn, $payload);
                if ($eventTenant === null) {
                    $sql .= " AND tenant_id IS NULL";
                } else {
                    $sql .= " AND (tenant_id IS NULL OR tenant_id = ?)";
                    $args[] = $eventTenant;
                }
            }
            // Discussion #304: in the order set on Workflows -> Run order. 0 = not placed yet, so
            // those run after the placed ones, oldest first - exactly today's order for an install
            // that never sets one.
            if ($ordered) $sql .= " ORDER BY (run_order = 0), run_order, id";
            else          $sql .= " ORDER BY id";
            $stmt = $conn->prepare($sql);
            $stmt->execute($args);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stoppedBy = null;
            foreach ($rows as $wf) {
                if ($stoppedBy !== null) {
                    // An earlier workflow ran with "Stop here" ticked: this one does not run, and its
                    // run log says which one stopped it - so nobody wonders why it never fired.
                    self::recordAbortedRun($wf, $event, $payload, false, false,
                        'Not run: "' . $stoppedBy['name'] . '" ran first and stops the workflows after it for this event (Run order).',
                        'skipped', 'stopped_by');
                    continue;
                }
                $res = self::run($wf, $event, $payload, /*isManual*/ false);
                // "Runs" = its conditions matched and its actions ran - even if one of them failed,
                // because it still acted on the record. Skipped (conditions did not match) and
                // aborted (loop protection, module off) did not run, so the next one gets its turn.
                if ($ordered && !empty($wf['stop_after']) && in_array($res['status'] ?? '', ['success', 'failed'], true)) {
                    $stoppedBy = $wf;
                }
            }
        } catch (Exception $e) {
            // Engine failures must not propagate to host modules.
            error_log('[WorkflowEngine::dispatch] ' . $e->getMessage());
        }
    }

    /**
     * Fire a single workflow with a synthetic payload — used by the
     * editor's "Test fire" button so the user can verify a rule without
     * waiting for a real event.
     *
     * Returns the workflow_executions row as an array (for the API to
     * surface back to the caller).
     *
     * @param int $workflowId  the workflows id to run
     * @param array $samplePayload  the payload to run against, standing in for a real event
     * @param bool $dryRun  true to record what the actions would do without running them
     */
    public static function manualFire(int $workflowId, array $samplePayload = [], bool $dryRun = false): array
    {
        $conn = connectToDatabase();
        $stmt = $conn->prepare("SELECT * FROM workflows WHERE id = ?");
        $stmt->execute([$workflowId]);
        $wf = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$wf) {
            throw new Exception('Workflow not found');
        }
        return self::run($wf, $wf['trigger_event'], $samplePayload, /*isManual*/ true, $dryRun);
    }

    // -----------------------------------------------------------------
    //  Core execution loop
    // -----------------------------------------------------------------

    /**
     * Loop-protection wrapper around runInner(). Refuses re-entrant / runaway
     * runs (see the class-level notes), recording a blocked attempt as an
     * 'aborted' execution row, and otherwise manages the request-scoped
     * counters around the real run.
     *
     * @param array $wf  the workflows row
     * @param string $event  the trigger event key
     * @param array $payload  the event payload
     * @param bool $isManual  true for "Test fire", which leaves the workflow's run statistics alone
     * @param bool $dryRun  true to preview the actions without running them
     */
    private static function run(array $wf, string $event, array $payload, bool $isManual, bool $dryRun = false): array
    {
        $wfId = (int)$wf['id'];

        // GH #217. Test fire and the REST API's fire reach here without dispatch():
        // a switched-off module gives a visible "aborted" run that says why.
        try {
            $off = self::moduleOffFor(connectToDatabase(), $event);
        } catch (Throwable $e) {
            $off = null;
        }
        if ($off !== null) {
            return self::recordAbortedRun($wf, $event, $payload, $isManual, $dryRun, moduleDisabledMessage($off));
        }

        if (in_array($wfId, self::$activeWorkflowIds, true)) {
            return self::recordAbortedRun($wf, $event, $payload, $isManual, $dryRun,
                'Loop protection: this workflow is already running in the current event chain — re-entry refused to prevent an infinite loop.');
        }
        if (self::$chainDepth >= self::MAX_CHAIN_DEPTH) {
            return self::recordAbortedRun($wf, $event, $payload, $isManual, $dryRun,
                'Loop protection: workflow chain depth limit (' . self::MAX_CHAIN_DEPTH . ') reached — execution aborted.');
        }
        if (self::$runsThisRequest >= self::MAX_RUNS_PER_REQUEST) {
            return self::recordAbortedRun($wf, $event, $payload, $isManual, $dryRun,
                'Loop protection: per-request workflow run limit (' . self::MAX_RUNS_PER_REQUEST . ') reached — execution aborted.');
        }

        self::$activeWorkflowIds[] = $wfId;
        self::$chainDepth++;
        self::$runsThisRequest++;
        $saved = [self::$ctxWorkflowId, self::$ctxExecutionId, self::$ctxWorkflowTenant, self::$ctxEventTenant];
        try {
            // GH #365: everything this run changes is the WORKFLOW's doing, not the
            // person whose request it happens to run inside. The bell reads this.
            require_once __DIR__ . '/../../includes/notification_actor.php';
            return NotificationActor::run(
                ['kind' => 'workflow', 'id' => null, 'name' => (string)($wf['name'] ?? ''), 'source' => 'workflow', 'workflow_id' => $wfId],
                fn() => self::runInner($wf, $event, $payload, $isManual, $dryRun)
            );
        } finally {
            [self::$ctxWorkflowId, self::$ctxExecutionId, self::$ctxWorkflowTenant, self::$ctxEventTenant] = $saved;
            // Pop this workflow off the active stack and unwind the depth even
            // if runInner threw, so one bad run can't wedge the counters for
            // the rest of the request.
            array_pop(self::$activeWorkflowIds);
            self::$chainDepth--;
        }
    }

    /**
     * Record a run that loop-protection refused to execute. Writes a single
     * 'aborted' execution row (status / step_log / error_message) so the
     * block is visible in the execution audit, and stamps the parent
     * workflow's last-run state for non-manual runs. Never throws.
     *
     * @param array $wf  the workflows row that was refused
     * @param string $event  the trigger event key
     * @param array $payload  the event payload, stored with the aborted row
     * @param bool $isManual  true for "Test fire", which leaves the workflow's last-run state alone
     * @param bool $dryRun  true when the refused run was a dry run
     * @param string $message  why loop protection refused it
     */
    private static function recordAbortedRun(array $wf, string $event, array $payload, bool $isManual, bool $dryRun, string $message,
                                             string $status = 'aborted', string $kind = 'loop_protection'): array
    {
        $wfId = (int)$wf['id'];
        if ($status === 'aborted') error_log('[WorkflowEngine] aborted run for workflow ' . $wfId . ': ' . $message);
        $stepLog = [['kind' => $kind, 'error' => $message]];
        try {
            $conn = connectToDatabase();
            $tCol = workflowTenancyReady($conn) ? ', tenant_id' : '';
            $tVal = $tCol ? ', ?' : '';
            $stmt = $conn->prepare(
                "INSERT INTO workflow_executions
                 (workflow_id, workflow_name, trigger_event, trigger_payload, status, is_dry_run, started_datetime, finished_datetime, step_log, error_message$tCol)
                 VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?$tVal)"
            );
            $vals = [$wfId, $wf['name'] ?? null, $event, json_encode($payload), $status, $dryRun ? 1 : 0, json_encode($stepLog), $message];
            if ($tCol) $vals[] = self::runTenantFor($conn, $wf, $payload);
            $stmt->execute($vals);
            $execId = (int)$conn->lastInsertId();
            // Reflect the block in the parent workflow's last-run state, but
            // don't bump run_count — nothing actually executed.
            if (!$isManual) {
                $conn->prepare(
                    "UPDATE workflows SET last_run_datetime = UTC_TIMESTAMP(), last_run_status = ? WHERE id = ?"
                )->execute([$status, $wfId]);
            }
        } catch (Exception $e) {
            error_log('[WorkflowEngine::recordAbortedRun] ' . $e->getMessage());
            $execId = null;
        }
        return [
            'execution_id'  => $execId,
            'workflow_id'   => $wfId,
            'status'        => $status,
            'step_log'      => $stepLog,
            'error_message' => $message,
        ];
    }

    /** Discussion #304: whether workflows.run_order / stop_after exist yet (Database Verification adds them). */
    public static function runOrderReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try { $conn->query("SELECT run_order, stop_after FROM workflows LIMIT 0"); $ready = true; }
        catch (PDOException $e) { $ready = false; }
        return $ready;
    }

    /**
     * Runs one workflow against one event: adds {{event}} and the readable
     * lookup names to the payload, records a running execution, checks the
     * conditions, runs the actions (or previews them on a dry run) and stores
     * the outcome and step log.
     *
     * Conditions that fail make the run "skipped"; an exception makes it
     * "failed". Last-run stats on the workflow are updated only for real,
     * non-manual runs.
     *
     * @param array $wf  the workflows row (id, name, conditions and actions as JSON)
     * @param string $event  the trigger event key
     * @param array $payload  the event payload
     * @param bool $isManual  true for "Test fire", which leaves the workflow's run statistics alone
     * @param bool $dryRun  true to preview the actions without running them
     * @writes workflow_executions - one row per run, with the payload and step log
     * @writes workflows(last_run_datetime, last_run_status, run_count)
     * @return array execution_id, workflow_id, status, is_dry_run, step_log, error_message
     */
    private static function runInner(array $wf, string $event, array $payload, bool $isManual, bool $dryRun = false): array
    {
        $conn = connectToDatabase();
        $stepLog = [];
        $status  = 'success';
        $errorMessage = null;

        // Make the event name addressable as {{event}} — the send_webhook
        // action's own default body template references it, so without this it
        // renders empty on every real run. Set before the payload snapshot is
        // stored so the audit shows exactly what the actions saw. A host module
        // that already supplied an `event` key keeps its own value.
        if (!array_key_exists('event', $payload)) {
            $payload['event'] = $event;
        }

        // Add everything a merge code might want that the raw event doesn't carry:
        // readable lookup names ({{ticket.priority_name}} → "Critical", not "4")
        // and human-facing references ({{ticket.number}} → "ETC-623-64409", not
        // the row id). Done here, once, before conditions and actions — so the
        // step log, the dry-run preview and every action see the same payload.
        // GH #209. Which company this run is for: the event's, or for a company's
        // own workflow fired by hand with a made-up payload, the workflow's. On the
        // payload as {{company.id}} / {{company.name}} unless the host set one.
        $runTenant = self::runTenantFor($conn, $wf, $payload);
        self::$ctxWorkflowTenant = (workflowTenancyReady($conn) && isset($wf['tenant_id']) && $wf['tenant_id'] !== null) ? (int)$wf['tenant_id'] : null;
        self::$ctxEventTenant    = $runTenant;
        if ($runTenant !== null && !isset($payload['company'])) {
            $payload['company'] = ['id' => $runTenant, 'name' => workflowCompanyName($conn, $runTenant)];
        }

        $payload = self::enrichPayloadForTemplates($conn, $payload);
        $payload = self::enrichWithReply($conn, $payload, false);   // discussion #451: from, subject...

        // Insert a "running" execution row so we have an id to update. The
        // workflow name is snapshotted so the run stays attributable after
        // its parent workflow is deleted (workflow_id goes NULL then).
        $tCol = workflowTenancyReady($conn) ? ', tenant_id' : '';
        $insert = $conn->prepare(
            "INSERT INTO workflow_executions
             (workflow_id, workflow_name, trigger_event, trigger_payload, status, is_dry_run, started_datetime$tCol)
             VALUES (?, ?, ?, ?, 'running', ?, UTC_TIMESTAMP()" . ($tCol ? ', ?' : '') . ")"
        );
        $vals = [
            (int)$wf['id'],
            $wf['name'] ?? null,
            $event,
            json_encode($payload),
            $dryRun ? 1 : 0,
        ];
        if ($tCol) $vals[] = $runTenant;
        $insert->execute($vals);
        $execId = (int)$conn->lastInsertId();
        self::$ctxWorkflowId  = (int)$wf['id'];
        self::$ctxExecutionId = $execId;

        try {
            $conditions = self::decodeJsonField($wf['conditions']);
            $actions    = self::decodeJsonField($wf['actions']);

            // Discussion #451: the reply's text, AFTER the snapshot above - so it is not copied
            // into the run history - and only for a workflow that uses it.
            require_once dirname(__DIR__, 2) . '/includes/workflow_reply.php';
            if (workflowReplyTextWanted($conditions, $actions)) {
                $payload = self::enrichWithReply($conn, $payload, true);
            }
            // GH #504: the last message an analyst sent - same rules as the reply text above.
            if (workflowLastMessageWanted($conditions, $actions)) {
                $payload = self::enrichWithLastMessage($conn, $payload);
            }
            // Discussion #539: the request the ticket was raised with - same rules again.
            if (workflowFirstMessageWanted($conditions, $actions)) {
                $payload = self::enrichWithFirstMessage($conn, $payload);
            }

            // Conditions — AND semantics. If any fails the run is "skipped".
            $conditionsPassed = self::evaluateConditions($conditions, $payload, $stepLog);
            if (!$conditionsPassed) {
                $status = 'skipped';
            } else {
                [$status, $errorMessage] = self::executeActionList($actions, $payload, $stepLog, $dryRun);
            }
        } catch (Exception $e) {
            $status = 'failed';
            $errorMessage = $e->getMessage();
            $stepLog[] = ['kind' => 'engine_error', 'error' => $e->getMessage()];
        }

        // Update execution row with the final state.
        $update = $conn->prepare(
            "UPDATE workflow_executions
             SET status = ?, finished_datetime = UTC_TIMESTAMP(), step_log = ?, error_message = ?
             WHERE id = ?"
        );
        $update->execute([$status, json_encode($stepLog), $errorMessage, $execId]);

        // Update parent workflow stats — only for real, non-manual runs, so
        // neither "Test fire" nor a dry run pollutes the production counters.
        if (!$isManual && !$dryRun) {
            $updateWf = $conn->prepare(
                "UPDATE workflows
                 SET last_run_datetime = UTC_TIMESTAMP(),
                     last_run_status = ?,
                     run_count = run_count + 1
                 WHERE id = ?"
            );
            $updateWf->execute([$status, (int)$wf['id']]);
        }

        return [
            'execution_id'   => $execId,
            'workflow_id'    => (int)$wf['id'],
            'status'         => $status,
            'is_dry_run'     => $dryRun,
            'step_log'       => $stepLog,
            'error_message'  => $errorMessage,
        ];
    }

    /**
     * The catalogue label for an action type — what a dry run reports it
     * "would have" done. Falls back to the raw type for an action the
     * catalogue no longer knows about.
     *
     * @param string $type  the action type, e.g. 'send_email'
     */
    private static function describeAction(string $type): string
    {
        return self::availableActions()[$type]['label'] ?? $type;
    }

    /**
     * Render an action's args for a dry run: every {{variable}} substituted
     * against the real payload, so what you read in the log is exactly the
     * value the handler would have been handed.
     *
     * The signing secret is redacted — a dry run is a debugging surface and
     * must not become a way to read a secret back out of a saved workflow.
     *
     * @param array $args  the action's saved args
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function previewArgs(array $args, array $payload): array
    {
        $out = [];
        foreach ($args as $k => $v) {
            if ($k === 'secret') {
                $out[$k] = ($v === '' || $v === null) ? '' : '(set — redacted)';
                continue;
            }
            $out[$k] = is_string($v) ? self::renderTemplate($v, $payload) : $v;
        }
        return $out;
    }

    // -----------------------------------------------------------------
    //  Conditions
    // -----------------------------------------------------------------

    /**
     * True when every condition matches the payload (AND), or there are none.
     * Each condition checked is added to the step log, and checking stops at the
     * first that fails.
     *
     * @param array $conditions  the workflow's conditions, each [field, op, value]
     * @param array $payload  the run's payload the fields are read from
     * @param array $stepLog  the run's step log, by reference; one entry is added per condition checked
     */
    private static function evaluateConditions(array $conditions, array $payload, array &$stepLog): bool
    {
        if (empty($conditions)) {
            return true;
        }
        foreach ($conditions as $i => $cond) {
            $entry = self::evaluateOneCondition(is_array($cond) ? $cond : [], $payload);
            $stepLog[] = ['kind' => 'condition', 'index' => $i] + $entry;
            if (!$entry['passed']) return false;
        }
        return true;
    }

    /**
     * One condition against the payload: the step-log facts, with 'passed'.
     * Shared by the workflow's own conditions and an If branch's (GH #364).
     *
     * @param array $cond  {field, op, value}
     * @param array $payload  the run's payload the field is read from
     * @return array{field: string, op: string, value: mixed, actual: mixed, passed: bool}
     */
    private static function evaluateOneCondition(array $cond, array $payload): array
    {
        $field = (string)($cond['field'] ?? '');
        $op    = (string)($cond['op']    ?? 'equals');
        $value = $cond['value'] ?? null;
        $actual = self::dotGet($payload, $field);
        // GH #298. A category condition also matches the subcategories of what
        // it names, unless Tickets -> Settings -> Categories says exact only.
        $tested = $value;
        $withSubs = false;
        if (in_array($field, self::CATEGORY_FIELDS, true) && in_array($op, ['in', 'not_in'], true) && self::categoryMatchIncludesSubcategories()) {
            $tested = self::categoryIdsWithDescendants($value);
            $withSubs = true;
        }
        $out = ['field' => $field, 'op' => $op, 'value' => $value, 'actual' => $actual, 'passed' => self::evaluateOperator($op, $actual, $tested)];
        if ($withSubs) $out['includes_subcategories'] = true;
        return $out;
    }

    /**
     * Adds ticket.category_id to a ticket event's payload when the caller did not send it (GH #298).
     *
     * Ticket events are built in a dozen places; rather than teach each one the field, the
     * engine reads it once here. Only for ticket.* events with a ticket id, only when absent -
     * a payload that says category_id (even null) is believed.
     *
     * @param string $event  the trigger event key
     * @param array $payload  the event's payload
     */
    private static function withTicketCategory(PDO $conn, string $event, array $payload): array
    {
        if (!str_starts_with($event, 'ticket.') || !is_array($payload['ticket'] ?? null)) return $payload;
        if (array_key_exists('category_id', $payload['ticket'])) return $payload;
        $id = (int)($payload['ticket']['id'] ?? 0);
        if ($id <= 0) return $payload;
        try {
            $s = $conn->prepare("SELECT category_id FROM tickets WHERE id = ?");
            $s->execute([$id]);
            $v = $s->fetchColumn();
            $payload['ticket']['category_id'] = ($v === false || $v === null) ? null : (int)$v;
        } catch (Throwable) { /* before Database Verify: no category, condition does not match */ }
        return $payload;
    }

    /**
     * Does a category condition also match subcategories? Tickets -> Settings -> Categories,
     * 'workflow_category_match': 'tree' (never saved - the default) or 'exact'. GH #298.
     */
    public static function categoryMatchIncludesSubcategories(): bool
    {
        try {
            $s = connectToDatabase()->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'workflow_category_match'");
            $s->execute();
            return $s->fetchColumn() !== 'exact';
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * The categories named, plus every category beneath them (depth is capped at 3, so
     * two rounds at most). Ids as strings, like the editor saves them. GH #298.
     *
     * @param mixed $value  the condition's value: a list of ids, one id, or "1,2"
     */
    private static function categoryIdsWithDescendants($value): array
    {
        $ids = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : [$value]);
        $ids = array_values(array_unique(array_filter(array_map(fn($x) => (int)trim((string)$x), $ids))));
        if (!$ids) return [];
        try {
            $conn = connectToDatabase();
            $all = $ids;
            $frontier = $ids;
            for ($round = 0; $frontier && $round < 5; $round++) {
                $st = $conn->prepare('SELECT id FROM ticket_categories WHERE parent_id IN (' . implode(',', array_fill(0, count($frontier), '?')) . ')');
                $st->execute($frontier);
                $frontier = array_values(array_diff(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), $all));
                $all = array_merge($all, $frontier);
            }
            return array_map('strval', $all);
        } catch (Throwable) {
            return array_map('strval', $ids);
        }
    }

    /**
     * Applies one condition operator to the payload value and the configured value; numeric operators need both sides numeric.
     *
     * @param string $op  an operator key from availableOperators(); an unknown one fails the condition
     * @param mixed $actual  the value found in the payload (null when the field is absent)
     * @param mixed $value  the value the condition was configured with
     */
    private static function evaluateOperator(string $op, $actual, $value): bool
    {
        switch ($op) {
            case 'equals':       return self::loose_equal($actual, $value);
            case 'not_equals':   return !self::loose_equal($actual, $value);
            // `in` / `not_in` accept an array of values for OR semantics.
            // Tolerant on the input shape: a single scalar is treated as a
            // 1-element list, and a comma-separated string is split — so
            // older workflows that stored "1,2" as a string still work.
            case 'in':           return self::value_in_list($actual, $value);
            case 'not_in':       return !self::value_in_list($actual, $value);
            case 'contains':     return self::textContains($actual, $value);
            case 'not_contains': return !self::textContains($actual, $value);
            case 'gt':           return is_numeric($actual) && is_numeric($value) && $actual > $value;
            case 'lt':           return is_numeric($actual) && is_numeric($value) && $actual < $value;
            case 'is_empty':     return $actual === null || $actual === '' || $actual === [];
            case 'is_not_empty': return !($actual === null || $actual === '' || $actual === []);
        }
        return false;
    }

    /**
     * The `contains` test: ignores capitals, and spaces around the typed value.
     *
     * It was str_contains(), so "abc.com" did not match User@ABC.com and a
     * pasted "abc.com " matched nothing at all - and the run said only
     * "conditions did not match". An email domain has no case, a subject's
     * "Urgent" is the same word as "urgent", and mail rules in Outlook and Gmail
     * match this way, so this is the behaviour rather than a setting (GH #214).
     * A blank value matches nothing, as before.
     *
     * @param mixed $actual  the value found in the payload
     * @param mixed $value  the text the condition was configured with
     */
    private static function textContains($actual, $value): bool
    {
        if (!is_string($actual) || !is_string($value)) return false;
        $value = trim($value);
        return $value !== '' && mb_stripos($actual, $value) !== false;
    }

    /**
     * True if `$actual` matches any value in `$list`. `$list` can be an
     * array, a comma-separated string, or a single scalar. Comparison uses
     * loose-equal (string cast both sides) so ids stored as numbers in the
     * payload match the strings the form serialises.
     *
     * @param mixed $actual  the value found in the payload
     * @param mixed $list  the allowed values: an array, a comma-separated string or a single value
     */
    private static function value_in_list($actual, $list): bool
    {
        if (is_string($list)) {
            // Split comma-separated values; trim whitespace around each.
            $list = array_map('trim', explode(',', $list));
        }
        if (!is_array($list)) {
            $list = [$list];
        }
        foreach ($list as $candidate) {
            if (self::loose_equal($actual, $candidate)) return true;
        }
        return false;
    }

    /**
     * Compares two values as strings, so a typed-in "4" equals a numeric id 4; null also equals an empty string.
     *
     * @param mixed $a  one value, e.g. the payload's
     * @param mixed $b  the other, e.g. the configured one
     */
    private static function loose_equal($a, $b): bool
    {
        // Cast both to string for comparison so the editor's typed-in values
        // (always strings from the form) match numeric ids loaded from the DB.
        if ($a === null && ($b === null || $b === '')) return true;
        return (string)$a === (string)$b;
    }

    // -----------------------------------------------------------------
    //  Action handlers
    // -----------------------------------------------------------------

    /**
     * Hands one action to its action_* handler by type and returns the handler's result; an unknown type throws.
     *
     * @param string $type  the action type, e.g. 'send_email'
     * @param array $args  the action's saved args, not yet rendered
     * @param array $payload  the run's payload, including earlier steps' results
     */
    private static function executeAction(string $type, array $args, array $payload)
    {
        // GH #274: a ticket action on a task workflow whose task has no ticket. Said plainly,
        // rather than "ticket_id is required", which reads like a broken workflow.
        if (isset($args['ticket_id']) && is_string($args['ticket_id']) && str_contains($args['ticket_id'], 'task.ticket_id')
            && trim(self::renderTemplate($args['ticket_id'], $payload)) === '' && $type !== 'create_task') {
            throw new Exception('This task is not linked to a ticket, so there is no ticket to act on. Add the condition "Task · Ticket" is not empty to run only for tasks that have one.');
        }
        switch ($type) {
            case 'set_task_status':     return self::action_set_task_status($args, $payload);    // GH #274
            case 'set_po_status':       return self::action_set_po_status($args, $payload);      // 7.0.0
            case 'link_po_to_ticket':   return self::action_link_po_to_ticket($args, $payload);  // 7.0.0
            case 'set_shipment_state':  return self::action_set_shipment_state($args, $payload); // #554
            case 'assign_task':         return self::action_assign_task($args, $payload);
            case 'add_task_comment':    return self::action_add_task_comment($args, $payload);
            case 'log_message':         return self::action_log_message($args, $payload);
            case 'set_ticket_status':   return self::action_set_ticket_status($args, $payload);
            case 'set_ticket_priority': return self::action_set_ticket_priority($args, $payload);
            case 'set_ticket_origin':   return self::action_set_ticket_origin($args, $payload);   // discussion #568
            case 'assign_ticket':       return self::action_assign_ticket($args, $payload);
            case 'add_ticket_note':     return self::action_add_ticket_note($args, $payload);
            case 'send_email':          return self::action_send_email($args, $payload);
            case 'create_task':         return self::action_create_task($args, $payload);
            case 'create_ticket':       return self::action_create_ticket($args, $payload);
            case 'create_project':      return self::action_create_project($args, $payload);
            case 'open_jml_case':       return self::action_open_jml_case($args, $payload);
            case 'send_webhook':        return self::action_send_webhook($args, $payload);
            case 'escalate_to_tracker':  return self::action_escalate_to_tracker($args, $payload);
            case 'send_note_to_tracker': return self::action_send_note_to_tracker($args, $payload);
            case 'attach_checklist':    return self::action_attach_checklist($args, $payload);
            case 'assign_ticket_team':    return self::action_ticket_field($args, $payload, 'team_id', 'assigned_team_id', 'team');
            case 'assign_ticket_replier': return self::action_assign_ticket_replier($args, $payload);           // GH #560
            case 'assign_ticket_department_team': return self::action_assign_ticket_department_team($args, $payload);   // GH #560
            case 'snooze_ticket':         return self::action_snooze_ticket($args, $payload);                    // GH #560
            case 'set_ticket_department': return self::action_ticket_field($args, $payload, 'department_id', 'department_id', 'department');
            case 'set_ticket_category':   return self::action_ticket_field($args, $payload, 'category_id', 'category_id', 'category');
            case 'set_ticket_field':      return self::action_set_ticket_field($args, $payload);
            case 'set_ticket_type':       return self::action_ticket_field($args, $payload, 'ticket_type_id', 'ticket_type_id', 'type');
            default:
                throw new Exception("Unknown action type: {$type}");
        }
    }

    /**
     * Substitute `{{path.to.field}}` placeholders in a string with values
     * read from the payload via dot-notation. Missing fields render as
     * empty. Arrays are JSON-encoded so a list-valued field renders as
     * something rather than the surprising-PHP-default of "Array".
     *
     * This is what makes `subject: "Ticket {{ticket.id}} closed"` work —
     * the engine resolves it against the dispatch payload before passing
     * the string to the action handler.
     */
    /**
     * Run an ordered list of actions against a payload.
     *
     * Extracted from runInner() when forms grew their own action lists (#95), so
     * a form's "when submitted" list and a stored workflow's actions run through
     * exactly one implementation. Two copies of this loop would drift on the
     * first change to error handling or chaining, and the difference would only
     * ever show up as "it behaves differently from the form editor".
     *
     * $payload and $stepLog are by reference: the payload accumulates each
     * step's result for the steps after it, and the caller owns the log.
     *
     * @param array $actions  the actions in order, each [type, args]
     * @param array $payload  the run's payload, by reference; each step's result is added for the next
     * @param array $stepLog  the run's step log, by reference
     * @param bool $dryRun  true to record what each action would do without running it
     * @return array{0: string, 1: ?string} [status, errorMessage]
     */
    private static function executeActionList(array $actions, array &$payload, array &$stepLog, bool $dryRun = false, int $depth = 0): array
    {
        foreach ($actions as $i => $action) {
            $type = $action['type'] ?? '';
            $args = $action['args'] ?? [];

            // GH #364: a branch picks one path and runs its actions through this same loop.
            if (in_array($type, self::BRANCH_TYPES, true)) {
                $failed = self::executeBranch($type, is_array($args) ? $args : [], $i, $payload, $stepLog, $dryRun, $depth);
                if ($failed !== null) return ['failed', $failed];
                continue;
            }

            // GH #217. An action whose module is switched off for the install is
            // skipped and says so - like a confidential ticket's email, the run
            // goes on with the next action rather than failing the whole chain.
            $actionModule = self::ACTION_MODULES[$type] ?? null;
            if ($actionModule !== null && !moduleIsEnabled(connectToDatabase(), $actionModule)) {
                $stepLog[] = [
                    'kind'   => 'action',
                    'index'  => $i,
                    'type'   => $type,
                    'status' => 'skipped',
                    'result' => ['skipped' => true, 'reason' => moduleDisabledMessage($actionModule), 'module_disabled' => $actionModule],
                ];
                continue;
            }

            // Dry run: resolve the action exactly as far as we can WITHOUT
            // touching anything — substitute the {{variables}} and record the
            // args the handler would have received, then move on. Nothing is
            // written, sent or queued.
            if ($dryRun) {
                if ($type !== 'send_webhook') $payload = self::fullForTemplates($args, $payload);   // #275: the preview shows it too
                $stepLog[] = [
                    'kind'       => 'action',
                    'index'      => $i,
                    'type'       => $type,
                    'status'     => 'dry_run',
                    'would_run'  => self::describeAction($type),
                    'would_args' => self::previewArgs($args, self::replyTextForAction($type, $payload)),
                ];
                continue;
            }

            try {
                // GH #275: {{<record>.full...}} in ANY action, not only a webhook.
                if ($type !== 'send_webhook') $payload = self::fullForTemplates($args, $payload);
                $result = self::executeAction($type, $args, self::replyTextForAction($type, $payload));   // #451
                // Feed the result forward so a later action can use what an
                // earlier one produced — "raise a ticket, then email the
                // requester about it" is two actions, and the second one has to
                // be able to name the first one's ticket.
                // TRAP (GH #364): inside a branch only {{last}} moves - $i counts within the
                // branch, so writing steps[$i + 1] would overwrite a top-level action's result.
                // The branch puts its last result in its own top-level slot when it ends.
                if ($depth === 0) self::mergeStepResult($payload, $i, $result);
                elseif (is_array($result) && $result !== []) $payload['last'] = $result;
                $step = [
                    'kind'   => 'action',
                    'index'  => $i,
                    'type'   => $type,
                    'status' => !empty($result['skipped']) && !empty($result['attention']) ? 'skipped' : 'success',
                    'result' => $result,
                ];
                // An action that did not do all it was asked, for a reason somebody should fix
                // (a tasks-only checklist, say). The run still succeeds and goes on; the note
                // shows on the step, the 'Needs a look' filter finds it, and the Watchtower
                // Workflows card counts it. TRAP: the card and the filter match the JSON text
                // '"attention":' in step_log - keep the key name.
                if (!empty($result['attention'])) $step['attention'] = (string)$result['attention'];
                $stepLog[] = $step;
            } catch (Exception $e) {
                $stepLog[] = [
                    'kind'   => 'action',
                    'index'  => $i,
                    'type'   => $type,
                    'status' => 'failed',
                    'error'  => $e->getMessage(),
                ];
                // Stop the chain. A later action almost always assumes the
                // earlier one worked — emailing somebody about a ticket that
                // was never raised is worse than not emailing them.
                return ['failed', "Action {$i} ({$type}): " . $e->getMessage()];
            }
        }
        return ['success', null];
    }

    /**
     * Loads the API-shaped `<record>.full` into the payload when an action's args use it (GH #275).
     *
     * It used to be filled only inside send_webhook, so `{{task.full.ticket_id}}` - any field of the
     * record the REST API returns - was blank in every other action. Loaded once per run (the loader
     * skips a record that already has `.full`) and only when an arg mentions `.full`, so a plain
     * action costs no query.
     *
     * TRAP: never for a CONFIDENTIAL ticket. send_webhook redacts one to its number and status before
     * it enriches (ticketRedactForOutbound()), and an email or a note must not get round that by
     * asking for `{{ticket.full.subject}}` - so a confidential ticket simply has no `.full`.
     *
     * @param array $args  the action's saved args, searched (recursively) for '.full'
     * @param array $payload  the run's payload
     */
    private static function fullForTemplates(array $args, array $payload): array
    {
        $mentions = false;
        array_walk_recursive($args, function ($v) use (&$mentions) {
            if (is_string($v) && str_contains($v, '.full')) $mentions = true;
        });
        if (!$mentions) return $payload;
        try {
            $conn = connectToDatabase();
            require_once dirname(__DIR__, 2) . '/includes/ticket_sensitivity.php';
            $tid = (int)($payload['ticket']['id'] ?? ($payload['ticket_id'] ?? 0));
            if ($tid > 0 && ticketIsConfidential($conn, $tid)) return $payload;
            return self::enrichWithFullObjects($conn, $payload);
        } catch (Throwable) {
            return $payload;   // best effort, as for webhooks: the action runs, the code is blank
        }
    }

    /**
     * Run a list of actions that belongs to something OTHER than a stored
     * workflow — today, a form's own "when submitted / approved / rejected"
     * list (#95).
     *
     * Logged to `workflow_executions` like any other run, with `workflow_id`
     * NULL and the form's name in `workflow_name` (the column is nullable and
     * carries a name snapshot precisely so a run can outlive, or never have,
     * a parent row). Without this a form's automation would be the one kind
     * nobody could audit — and "it didn't do anything and I can't see why" is
     * the worst failure mode automation has.
     *
     * Never throws: the caller is a form submission or an approval decision,
     * and neither may fail because a rule someone configured is wrong.
     *
     * @param string $label  the name stored as workflow_name in the run history, e.g. the form's name
     * @param string $event  the event key it ran for, e.g. 'form.submitted'
     * @param array $actions  the actions in order, each [type, args]
     * @param array $payload  the event payload
     * @return array{status: string, execution_id: ?int, steps: array}
     */
    public static function runActionList(string $label, string $event, array $actions, array $payload): array
    {
        if (!$actions) return ['status' => 'skipped', 'execution_id' => null, 'steps' => []];

        $stepLog = [];
        $status  = 'success';
        $errorMessage = null;
        $execId = null;

        try {
            $conn = connectToDatabase();
            if (!array_key_exists('event', $payload)) $payload['event'] = $event;
            // GH #209. A form's own list belongs to no company's workflow, so no
            // company guard - but its run holds the submission, so it is filed
            // under the event's company like any other.
            $savedCtx = [self::$ctxWorkflowTenant, self::$ctxEventTenant];
            self::$ctxWorkflowTenant = null;
            self::$ctxEventTenant    = workflowTenancyActive($conn) ? workflowEventTenantId($conn, $payload) : null;
            if (self::$ctxEventTenant !== null && !isset($payload['company'])) {
                $payload['company'] = ['id' => self::$ctxEventTenant, 'name' => workflowCompanyName($conn, self::$ctxEventTenant)];
            }
            $payload = self::enrichPayloadForTemplates($conn, $payload);

            $tCol = workflowTenancyReady($conn) ? ', tenant_id' : '';
            $insert = $conn->prepare(
                "INSERT INTO workflow_executions
                 (workflow_id, workflow_name, trigger_event, trigger_payload, status, is_dry_run, started_datetime$tCol)
                 VALUES (NULL, ?, ?, ?, 'running', 0, UTC_TIMESTAMP()" . ($tCol ? ', ?' : '') . ")"
            );
            $vals = [$label, $event, json_encode($payload)];
            if ($tCol) $vals[] = self::$ctxEventTenant;
            $insert->execute($vals);
            $execId = (int)$conn->lastInsertId();
            self::$ctxExecutionId = $execId;

            // GH #365: a form's own action list acts as itself, like a workflow.
            require_once __DIR__ . '/../../includes/notification_actor.php';
            [$status, $errorMessage] = NotificationActor::run(
                ['kind' => 'workflow', 'id' => null, 'name' => $label, 'source' => 'workflow'],
                // A closure capturing BY REFERENCE, not an arrow fn: executeActionList()
                // fills $stepLog and may change $payload through its & parameters, and an
                // arrow fn would hand it copies - the step log would come back empty.
                function () use ($actions, &$payload, &$stepLog) { return self::executeActionList($actions, $payload, $stepLog, false); }
            );

            $conn->prepare(
                "UPDATE workflow_executions
                    SET status = ?, finished_datetime = UTC_TIMESTAMP(), step_log = ?, error_message = ?
                  WHERE id = ?"
            )->execute([$status, json_encode($stepLog), $errorMessage, $execId]);
        } catch (Throwable $e) {
            // An engine fault must not take down a form submission. Same
            // contract dispatch() already honours.
            error_log('Form action list failed (' . $label . '): ' . $e->getMessage());
            $status = 'failed';
        } finally {
            self::$ctxExecutionId = null;
            if (isset($savedCtx)) [self::$ctxWorkflowTenant, self::$ctxEventTenant] = $savedCtx;
        }

        return ['status' => $status, 'execution_id' => $execId, 'steps' => $stepLog];
    }

    // -----------------------------------------------------------------
    //  Branching (GH #364)
    // -----------------------------------------------------------------

    /**
     * Run one branch: decide the path, log the decision, run that path's actions.
     *
     * The decision is read-only, so a dry run decides for real and shows which path it
     * would take; only the actions on that path are dry-run. The path's own steps nest
     * inside the branch's step-log entry ('steps'), so the run history can draw them
     * under the decision. Nothing matching takes Otherwise / Default - always, and the
     * entry says so, including when the field was missing.
     *
     * @param string $type  'branch_if' or 'branch_switch'
     * @param array $args  the branch's args (see BRANCH_TYPES)
     * @param int $index  its position in the list it sits in
     * @param array $payload  the run's payload, by reference
     * @param array $stepLog  the list's step log, by reference
     * @param bool $dryRun  record what would happen without doing it
     * @param int $depth  0 for a branch in the workflow's own list, 1 inside one branch, ...
     * @return ?string  null, or the error that failed the run
     */
    private static function executeBranch(string $type, array $args, int $index, array &$payload, array &$stepLog, bool $dryRun, int $depth): ?string
    {
        $entry = ['kind' => 'branch', 'index' => $index, 'type' => $type, 'depth' => $depth];
        if ($depth >= self::MAX_BRANCH_DEPTH) {
            $entry['status'] = 'failed';
            $entry['error']  = 'Branches can only go ' . self::MAX_BRANCH_DEPTH . ' deep.';
            $stepLog[] = $entry;
            return "Action {$index} ({$type}): " . $entry['error'];
        }
        $path = null;   // ['key' => 'branch:0' | 'case:1' | 'otherwise' | 'default', 'label' => .., 'actions' => [..]]
        if ($type === 'branch_if') {
            $entry['checked'] = [];
            foreach (array_values(is_array($args['branches'] ?? null) ? $args['branches'] : []) as $bi => $br) {
                if (!is_array($br)) continue;
                $match = ($br['match'] ?? 'all') === 'any' ? 'any' : 'all';
                $conds = array_values(array_filter(is_array($br['conditions'] ?? null) ? $br['conditions'] : [], 'is_array'));
                $results = [];
                $ok = $match === 'all';   // all: true until one fails; any: false until one passes
                foreach ($conds as $c) {
                    $r = self::evaluateOneCondition($c, $payload);
                    $results[] = $r;
                    if ($match === 'all' && !$r['passed']) { $ok = false; break; }
                    if ($match === 'any' && $r['passed'])  { $ok = true;  break; }
                }
                if (!$conds) $ok = false;   // a branch with no conditions never matches - it would hide Otherwise
                $entry['checked'][] = ['branch' => $bi, 'label' => (string)($br['label'] ?? ''), 'match' => $match, 'conditions' => $results, 'passed' => $ok];
                if ($ok) { $path = ['key' => 'branch:' . $bi, 'label' => (string)($br['label'] ?? ''), 'actions' => $br['actions'] ?? []]; break; }
            }
            if ($path === null) $path = ['key' => 'otherwise', 'label' => '', 'actions' => $args['otherwise']['actions'] ?? []];
        } else {
            $field   = (string)($args['field'] ?? '');
            $compare = ($args['compare'] ?? 'equals') === 'contains' ? 'contains' : 'equals';
            $actual  = self::dotGet($payload, $field);
            $entry += ['field' => $field, 'compare' => $compare, 'actual' => $actual];
            $missing = $actual === null || $actual === '' || $actual === [];
            if (!$missing) {
                foreach (array_values(is_array($args['cases'] ?? null) ? $args['cases'] : []) as $ci => $case) {
                    if (!is_array($case)) continue;
                    if (self::switchCaseMatches($field, $compare, $actual, $case['values'] ?? [])) {
                        $path = ['key' => 'case:' . $ci, 'label' => (string)($case['label'] ?? ''), 'actions' => $case['actions'] ?? []];
                        break;
                    }
                }
            }
            if ($path === null) {
                $path = ['key' => 'default', 'label' => '', 'actions' => $args['default']['actions'] ?? []];
                $entry['reason'] = $missing ? 'missing' : 'no_match';
            }
        }
        $entry['taken'] = $path['key'];
        if ($path['label'] !== '') $entry['taken_label'] = $path['label'];
        $actions = array_values(array_filter(is_array($path['actions']) ? $path['actions'] : [], 'is_array'));
        $entry['nothing_to_do'] = $actions === [];

        $inner = [];
        $before = $payload['last'] ?? null;
        unset($payload['last']);
        [$status, $error] = self::executeActionList($actions, $payload, $inner, $dryRun, $depth + 1);
        $entry['steps']  = $inner;
        $entry['status'] = $status === 'failed' ? 'failed' : ($dryRun ? 'dry_run' : 'success');
        $stepLog[] = $entry;
        // What the path produced is the branch's result: in its own slot at the top level,
        // so an action after the branch can use {{steps.N...}} whichever path ran.
        if (array_key_exists('last', $payload)) {
            if ($depth === 0) $payload['steps'][$index + 1] = $payload['last'];
        } elseif ($before !== null) {
            $payload['last'] = $before;   // a path that produced nothing leaves {{last}} as it was
        }
        return $status === 'failed' ? "Action {$index} ({$type}): " . ($error ?? 'failed') : null;
    }

    /**
     * Does a Choose-by-value case match? equals compares as text (an id stored as a number
     * matches the "4" the editor saves; a category also matches its subcategories when
     * Tickets -> Settings -> Categories says so); contains ignores capitals and spaces,
     * like the contains condition (GH #214).
     *
     * @param string $field  the field chosen on
     * @param string $compare  'equals' or 'contains'
     * @param mixed $actual  the payload's value
     * @param mixed $values  the case's values: an array, or a comma-separated string
     */
    private static function switchCaseMatches(string $field, string $compare, $actual, $values): bool
    {
        if (is_string($values)) $values = array_map('trim', explode(',', $values));
        if (!is_array($values)) $values = [$values];
        $values = array_values(array_filter($values, fn($v) => $v !== null && trim((string)$v) !== ''));
        if (!$values) return false;
        if ($compare === 'contains') {
            foreach ($values as $v) if (self::textContains(is_scalar($actual) ? (string)$actual : null, (string)$v)) return true;
            return false;
        }
        if (in_array($field, self::CATEGORY_FIELDS, true) && self::categoryMatchIncludesSubcategories()) {
            $values = self::categoryIdsWithDescendants($values);
        }
        return self::value_in_list($actual, $values);
    }

    /**
     * Make an actions list safe to store: every branch gets its Otherwise / Default (empty
     * if missing) and only the keys the engine reads. Plain actions pass through untouched,
     * so a workflow without branches is stored exactly as before. Canvas positions (x, y)
     * on the top-level entries are kept.
     *
     * @param array $actions  an actions list (validated with validateActionTree() first)
     */
    public static function normaliseActionTree(array $actions): array
    {
        $out = [];
        foreach (array_values($actions) as $a) {
            if (!is_array($a)) continue;
            $type = (string)($a['type'] ?? '');
            if (!in_array($type, self::BRANCH_TYPES, true)) { $out[] = $a; continue; }
            $args = is_array($a['args'] ?? null) ? $a['args'] : [];
            $list = fn($x) => self::normaliseActionTree(is_array($x) ? $x : []);
            if ($type === 'branch_if') {
                $branches = [];
                foreach (array_values(is_array($args['branches'] ?? null) ? $args['branches'] : []) as $br) {
                    if (!is_array($br)) continue;
                    $conds = [];
                    foreach (array_values(is_array($br['conditions'] ?? null) ? $br['conditions'] : []) as $c) {
                        if (is_array($c)) $conds[] = ['field' => (string)($c['field'] ?? ''), 'op' => (string)($c['op'] ?? 'equals'), 'value' => $c['value'] ?? null];
                    }
                    $branches[] = ['label' => trim((string)($br['label'] ?? '')), 'match' => ($br['match'] ?? 'all') === 'any' ? 'any' : 'all',
                                   'conditions' => $conds, 'actions' => $list($br['actions'] ?? [])];
                }
                $norm = ['branches' => $branches, 'otherwise' => ['actions' => $list($args['otherwise']['actions'] ?? [])]];
            } else {
                $cases = [];
                foreach (array_values(is_array($args['cases'] ?? null) ? $args['cases'] : []) as $c) {
                    if (!is_array($c)) continue;
                    $vals = $c['values'] ?? [];
                    if (is_string($vals)) $vals = array_map('trim', explode(',', $vals));
                    $vals = array_values(array_filter(array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', is_array($vals) ? $vals : []), fn($v) => $v !== ''));
                    $cases[] = ['label' => trim((string)($c['label'] ?? '')), 'values' => $vals, 'actions' => $list($c['actions'] ?? [])];
                }
                $norm = ['field' => (string)($args['field'] ?? ''), 'compare' => ($args['compare'] ?? 'equals') === 'contains' ? 'contains' : 'equals',
                         'cases' => $cases, 'default' => ['actions' => $list($args['default']['actions'] ?? [])]];
            }
            $row = ['type' => $type, 'args' => $norm];
            foreach (['x', 'y'] as $k) if (isset($a[$k])) $row[$k] = $a[$k];
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Why this actions list cannot be stored, or null when it can. Every entry, at every
     * depth, is a catalogue action or a branch; a branch is no deeper than MAX_BRANCH_DEPTH,
     * an If has at least one branch and each branch at least one condition, a Choose has a
     * field and at least one case. Used by every save route (the editor, the REST API).
     *
     * @param mixed $actions  the caller's actions (untrusted)
     * @param int $depth  internal: how many branches deep this list is
     * @param string $where  internal: the path, for the message, e.g. "actions[2] > case 1"
     */
    public static function validateActionTree($actions, int $depth = 0, string $where = 'actions'): ?string
    {
        if (!is_array($actions)) return "{$where} must be a list.";
        $catalogue = self::availableActions();
        foreach (array_values($actions) as $i => $a) {
            $at = "{$where}[{$i}]";
            if (!is_array($a)) return "{$at} must be an object with 'type' and 'args'.";
            $type = (string)($a['type'] ?? '');
            $args = $a['args'] ?? [];
            if (!is_array($args)) return "{$at}: 'args' must be an object.";
            if (isset($catalogue[$type])) continue;
            if (!in_array($type, self::BRANCH_TYPES, true)) return "Unknown action type: {$type}";
            if ($depth + 1 > self::MAX_BRANCH_DEPTH) return "{$at}: branches can only go " . self::MAX_BRANCH_DEPTH . ' deep.';
            if ($type === 'branch_if') {
                $branches = $args['branches'] ?? null;
                if (!is_array($branches) || !$branches) return "{$at}: an If needs at least one branch.";
                foreach (array_values($branches) as $bi => $br) {
                    $n = $bi + 1;
                    if (!is_array($br) || !is_array($br['conditions'] ?? null) || !$br['conditions']) return "{$at}: branch {$n} needs at least one condition.";
                    foreach ($br['conditions'] as $c) {
                        if (!is_array($c) || trim((string)($c['field'] ?? '')) === '') return "{$at}: branch {$n} has a condition with no field.";
                        if (!isset(self::availableOperators()[(string)($c['op'] ?? 'equals')])) return "{$at}: branch {$n} has an unknown operator.";
                    }
                    if (($e = self::validateActionTree($br['actions'] ?? [], $depth + 1, "{$at} > branch {$n}")) !== null) return $e;
                }
                if (($e = self::validateActionTree($args['otherwise']['actions'] ?? [], $depth + 1, "{$at} > otherwise")) !== null) return $e;
            } else {
                if (trim((string)($args['field'] ?? '')) === '') return "{$at}: Choose by value needs a field.";
                $cases = $args['cases'] ?? null;
                if (!is_array($cases) || !$cases) return "{$at}: Choose by value needs at least one case.";
                foreach (array_values($cases) as $ci => $c) {
                    $n = $ci + 1;
                    if (!is_array($c)) return "{$at}: case {$n} must be an object.";
                    if (($e = self::validateActionTree($c['actions'] ?? [], $depth + 1, "{$at} > case {$n}")) !== null) return $e;
                }
                if (($e = self::validateActionTree($args['default']['actions'] ?? [], $depth + 1, "{$at} > default")) !== null) return $e;
            }
        }
        return null;
    }

    /**
     * Every ordinary action in a list, at any depth, through $fn, which returns the action
     * (changed or not). For the code that must see EVERY action - webhook credential
     * encryption above all: a webhook inside a branch must be encrypted like any other.
     *
     * @param array $actions  an actions list
     * @param callable $fn  fn(array $action): array
     */
    public static function mapActionTree(array $actions, callable $fn): array
    {
        foreach ($actions as $i => $a) {
            if (!is_array($a)) continue;
            $type = (string)($a['type'] ?? '');
            if (!in_array($type, self::BRANCH_TYPES, true)) { $actions[$i] = $fn($a); continue; }
            $args = is_array($a['args'] ?? null) ? $a['args'] : [];
            if ($type === 'branch_if') {
                foreach (is_array($args['branches'] ?? null) ? $args['branches'] : [] as $bi => $br) {
                    if (is_array($br['actions'] ?? null)) $args['branches'][$bi]['actions'] = self::mapActionTree($br['actions'], $fn);
                }
                if (is_array($args['otherwise']['actions'] ?? null)) $args['otherwise']['actions'] = self::mapActionTree($args['otherwise']['actions'], $fn);
            } else {
                foreach (is_array($args['cases'] ?? null) ? $args['cases'] : [] as $ci => $c) {
                    if (is_array($c['actions'] ?? null)) $args['cases'][$ci]['actions'] = self::mapActionTree($c['actions'], $fn);
                }
                if (is_array($args['default']['actions'] ?? null)) $args['default']['actions'] = self::mapActionTree($args['default']['actions'], $fn);
            }
            $actions[$i]['args'] = $args;
        }
        return $actions;
    }
    /**
     * Make a completed action's result addressable by the actions after it.
     *
     * Two names for the same thing, because two different questions get asked:
     *   {{last.ticket_id}}     — "the action just before this one"
     *   {{steps.1.ticket_id}}  — "the first action, whatever has happened since"
     *
     * `last` is enough for the common two-action chain; `steps` is what a third
     * action needs, because by then `last` is the second action's result.
     *
     * ⚠️ `steps` is ONE-BASED. The editor numbers actions from 1 on screen, and a
     * merge code that disagreed with the number printed next to the action would
     * be wrong in the one place people copy it from.
     *
     * Nothing is merged for a failed action (the chain stops there anyway) or a
     * dry run (nothing ran, so there is no result to speak of — a later action's
     * preview shows the merge code unresolved, which is honest).
     *
     * @param array $payload  the run's payload, by reference
     * @param int $index  the action's zero-based position; stored one-based under steps
     * @param mixed $result  what the action returned; anything but a non-empty array is ignored
     */
    private static function mergeStepResult(array &$payload, int $index, $result): void
    {
        if (!is_array($result) || $result === []) return;
        $payload['steps'][$index + 1] = $result;
        $payload['last'] = $result;
    }

    /**
     * Replaces each {{path.to.field}} in a string with the payload value at that
     * dot path - empty when missing, JSON when the value is an array.
     *
     * @param string $tmpl  the text with {{path.to.field}} merge codes
     * @param array $payload  the run's payload the paths are read from
     */
    private static function renderTemplate(string $tmpl, array $payload): string
    {
        return preg_replace_callback('/\{\{\s*([^}]+?)\s*\}\}/', function ($m) use ($payload) {
            // Discussion #305: text functions after the path - {{form.first_name | first | lower}}.
            // A code with no | is read exactly as before.
            $parts = explode('|', $m[1]);
            $val = self::dotGet($payload, trim(array_shift($parts)));
            $s = is_array($val) ? json_encode($val) : ($val === null ? '' : (string)$val);
            foreach ($parts as $f) $s = self::applyMergeFunction($s, trim($f));
            return $s;
        }, $tmpl);
    }

    /**
     * The text functions a merge code can use after a | (discussion #305, Shadowtech87: a
     * username from "the first initial of the first name ... concatenated with the last name").
     * Each takes the text so far and gives new text; they chain left to right. Names and what
     * they do - the editor's help and tests/workflow-merge-functions.php read this list.
     *
     * TRAP: a fixed list of plain string functions, never a way to run code - and no regular
     * expressions: a pattern typed into a workflow could hang the server on the wrong text.
     */
    public const MERGE_FUNCTIONS = [
        'upper'      => 'CAPITALS',
        'lower'      => 'small letters',
        'title'      => 'Each Word Capitalised',
        'trim'       => 'spaces taken off both ends',
        'first'      => 'the first letter only',
        'left'       => 'left(3) - the first 3 letters',
        'right'      => 'right(4) - the last 4 letters',
        'first_word' => 'the first word',
        'last_word'  => 'the last word',
        'nospace'    => 'every space taken out',
        'replace'    => 'replace(" ", ".") - every space becomes a full stop',
        'default'    => 'default("not given") - used when the value is empty',
    ];

    /**
     * One text function on one value. An unknown name leaves the text as it was (a typo shows
     * up in the preview as the plain value, never as an error that stops the run).
     *
     * @param string $s  the text so far
     * @param string $call  the function as written: lower, left(3), replace(" ", ".")
     */
    private static function applyMergeFunction(string $s, string $call): string
    {
        if (!preg_match('/^([a-z_]+)\s*(?:\((.*)\))?$/s', $call, $m)) return $s;
        $args = [];
        if (isset($m[2]) && trim($m[2]) !== '') {
            // One argument each: "double", 'single' or a number. Unmatched groups come back null.
            preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|(-?\d+)/', $m[2], $am, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($am as $a) $args[] = ($a[3] ?? null) !== null ? (int)$a[3] : stripslashes((string)($a[1] ?? $a[2] ?? ''));
        }
        $words = fn(string $t) => preg_split('/\s+/u', trim($t), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        switch ($m[1]) {
            case 'upper':      return mb_strtoupper($s);
            case 'lower':      return mb_strtolower($s);
            case 'title':      return mb_convert_case(mb_strtolower($s), MB_CASE_TITLE);
            case 'trim':       return trim($s);
            case 'first':      return mb_substr(trim($s), 0, 1);
            case 'left':       return mb_substr($s, 0, max(0, (int)($args[0] ?? 1)));
            case 'right':      $n = max(0, (int)($args[0] ?? 1)); return $n === 0 ? '' : mb_substr($s, -$n);
            case 'first_word': return $words($s)[0] ?? '';
            case 'last_word':  $w = $words($s); return $w ? $w[count($w) - 1] : '';
            case 'nospace':    return preg_replace('/\s+/u', '', $s);
            case 'replace':    return isset($args[0]) && (string)$args[0] !== '' ? str_replace((string)$args[0], (string)($args[1] ?? ''), $s) : $s;
            case 'default':    return trim($s) === '' ? (string)($args[0] ?? '') : $s;
        }
        return $s;
    }

    /**
     * Resolve a single arg to a (rendered) string and trim it. Returns
     * '' if the arg is missing — handlers decide whether that's fatal.
     *
     * @param array $args  the action's saved args
     * @param string $key  the arg to read
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function argString(array $args, string $key, array $payload): string
    {
        $raw = $args[$key] ?? '';
        if ($raw === null) return '';
        $rendered = self::renderTemplate((string)$raw, $payload);
        return trim($rendered);
    }

    /**
     * Resolve a single arg to an int, or null if blank / non-numeric.
     * (Handler enforces required-ness if the arg matters.)
     *
     * @param array $args  the action's saved args
     * @param string $key  the arg to read
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function argInt(array $args, string $key, array $payload): ?int
    {
        $s = self::argString($args, $key, $payload);
        if ($s === '' || !is_numeric($s)) return null;
        return (int)$s;
    }

    /**
     * Resolve a checkbox arg (`'type' => 'bool'`).
     *
     * The editor stores it as a real JSON boolean, but a workflow saved before
     * the arg existed simply has no key at all — hence $default, which lets a
     * safety-shaped option like skip_if_linked default to ON for rules written
     * before it was added. Strings are tolerated because hand-edited JSON and
     * older saves can carry "0"/"false".
     *
     * @param array $args  the action's saved args
     * @param string $key  the arg to read
     * @param array $payload  the run's payload (not used - a checkbox holds no merge codes)
     * @param bool $default  the answer when the arg is missing, null or ''
     */
    private static function argBool(array $args, string $key, array $payload, bool $default = false): bool
    {
        if (!array_key_exists($key, $args)) return $default;
        $raw = $args[$key];
        if (is_bool($raw)) return $raw;
        if ($raw === null || $raw === '') return $default;
        $s = strtolower(trim((string)$raw));
        return !in_array($s, ['0', 'false', 'no', 'off'], true);
    }

    // -----------------------------------------------------------------
    //  Company boundary (GH #209)
    // -----------------------------------------------------------------
    //
    // 🔴 A company's own workflow acts only on that company's records. Enforced
    // here, in the handlers, and never left to a condition: anyone who can edit
    // a workflow can edit its conditions, and an action's ticket id is often a
    // number typed in or a merge code from an earlier step. Same rule as the
    // tracker connection check (integrationsCompaniesCompatible()) - hardcoded,
    // and before anything is written.
    //
    // A SHARED workflow is untouched: it runs for every company by design, and
    // only someone who can see every company may write one.

    /**
     * The company a run is filed under: the event's, else - for a company's own
     * workflow - the workflow's. Null when neither is known.
     *
     * @param array $wf  the workflows row
     * @param array $payload  the event payload
     */
    private static function runTenantFor(PDO $conn, array $wf, array $payload): ?int
    {
        if (!workflowTenancyActive($conn)) return null;
        $t = workflowEventTenantId($conn, $payload);
        if ($t === null && isset($wf['tenant_id']) && $wf['tenant_id'] !== null) $t = (int)$wf['tenant_id'];
        return $t;
    }

    /** Is this run a company's own workflow, on an install where that means something? */
    private static function companyGuardOn(PDO $conn): bool
    {
        return self::$ctxWorkflowTenant !== null && workflowTenancyActive($conn);
    }

    /**
     * Refuse a record that belongs to another company. For scoped data, where
     * NULL is the Default company's (tickets, tasks, form submissions).
     *
     * @param string $table  a developer literal, never user input
     * @param int $id  the record's id
     * @param string $what  what to call it in the message, e.g. 'ticket'
     */
    private static function assertRecordInRunCompany(PDO $conn, string $table, int $id, string $what): void
    {
        if (!self::companyGuardOn($conn)) return;
        $stmt = $conn->prepare("SELECT tenant_id FROM `$table` WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new Exception("Unknown {$what}: {$id}");
        $tid = $row['tenant_id'] === null ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
        if ($tid !== self::$ctxWorkflowTenant) throw new Exception(self::otherCompanyMessage($conn, ucfirst($what) . " {$id}"));
    }

    /**
     * Refuse a setting row that is another company's own. For rows where NULL is
     * SHARED (a shared mailbox, a shared checklist template), which every
     * company may use.
     *
     * @param string $table  a developer literal, never user input
     * @param int $id  the row's id
     * @param string $what  what to call it in the message, e.g. 'mailbox'
     */
    private static function assertSharedOrRunCompany(PDO $conn, string $table, int $id, string $what): void
    {
        if (!self::companyGuardOn($conn) || !tenancyColumnExists($conn, $table, 'tenant_id')) return;
        $stmt = $conn->prepare("SELECT tenant_id FROM `$table` WHERE id = ?");
        $stmt->execute([$id]);
        $v = $stmt->fetchColumn();
        if ($v === false || $v === null) return;   // unknown: the handler says so; NULL: shared
        if ((int)$v !== self::$ctxWorkflowTenant) throw new Exception(self::otherCompanyMessage($conn, "The {$what} {$id}"));
    }

    /**
     * Refuse an analyst who cannot see the workflow's company - a ticket or task
     * handed to somebody who cannot open it.
     *
     * @param int $analystId  the analyst being assigned
     */
    private static function assertAnalystReachesRunCompany(PDO $conn, int $analystId): void
    {
        if (!self::companyGuardOn($conn)) return;
        if (!analystCanAccessTenant($conn, $analystId, self::$ctxWorkflowTenant)) {
            throw new Exception("Analyst {$analystId} cannot see " . workflowCompanyName($conn, self::$ctxWorkflowTenant)
                . ', the company this workflow is for, so cannot be given its work.');
        }
    }

    /**
     * The message when a company's workflow reaches for another company's record.
     *
     * @param string $subject  the start of the sentence, e.g. 'Ticket 42'
     */
    private static function otherCompanyMessage(PDO $conn, string $subject): string
    {
        return $subject . ' belongs to another company. This workflow is for '
             . workflowCompanyName($conn, self::$ctxWorkflowTenant) . ' and only acts on its records.';
    }

    /**
     * assign_ticket_team, set_ticket_department, set_ticket_category (GH #209):
     * one ticket field, through TicketsService::updateTicket() so the change is
     * audited and fires the same events as one made on screen. A category is
     * checked against the ticket's own company and type first - the service
     * only checks that it exists.
     *
     * @param array $args  the action's args: ticket_id and the value arg
     * @param array $payload  the run's payload, for the {{merge codes}}
     * @param string $arg  the value's arg name, e.g. 'team_id'
     * @param string $column  the tickets column updateTicket() takes, e.g. 'assigned_team_id'
     * @param string $what  'team', 'department' or 'category', for messages
     * @writes tickets, ticket_audit
     */
    private static function action_ticket_field(array $args, array $payload, string $arg, string $column, string $what): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        $valueId  = self::argInt($args, $arg, $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        if (!$valueId)  throw new Exception("{$arg} is required");
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');

        $t = $conn->prepare('SELECT tenant_id, ticket_type_id FROM tickets WHERE id = ?');
        $t->execute([$ticketId]);
        $ticket = $t->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) throw new Exception("Unknown ticket_id: {$ticketId}");

        $tables = ['team' => ['teams', 'name'], 'department' => ['departments', 'name'], 'category' => ['ticket_categories', 'name'], 'type' => ['ticket_types', 'name']];
        [$table, $labelCol] = $tables[$what];
        $n = $conn->prepare("SELECT `$labelCol` FROM `$table` WHERE id = ?");
        $n->execute([$valueId]);
        $name = $n->fetchColumn();
        if ($name === false) throw new Exception("Unknown {$arg}: {$valueId}");

        if ($what === 'category') {
            // The same list the ticket's own Category picker offers: shared plus
            // the ticket's company's own, not hidden, active, and for its type.
            require_once dirname(__DIR__, 2) . '/includes/ticket_categories.php';
            $tenant = $ticket['tenant_id'] !== null ? (int)$ticket['tenant_id'] : (isMultiTenant($conn) ? getDefaultTenantId($conn) : null);
            $typeId = $ticket['ticket_type_id'] !== null ? (int)$ticket['ticket_type_id'] : null;
            $offered = ticketCategoriesResolved($conn, $tenant, ['activeOnly' => true, 'typeId' => $typeId]);
            if (!isset($offered[$valueId])) {
                throw new Exception("Category {$valueId} is not one this ticket can have - it belongs to another company, is retired, or is for a different ticket type.");
            }
            $name = $offered[$valueId]['path_label'];
        }
        if ($what === 'type') {
            // GH #230: the same list the ticket's own Type picker offers - active,
            // shared and not hidden by its company, or the company's own.
            require_once dirname(__DIR__, 2) . '/includes/ticket_type_rules.php';
            $tenant = $ticket['tenant_id'] !== null ? (int)$ticket['tenant_id'] : null;
            if (!isset(ticketTypeUsable($conn, $tenant)[$valueId])) {
                throw new Exception("Ticket type {$valueId} is not one this ticket can have - it belongs to another company, is hidden or is inactive.");
            }
        }

        require_once dirname(__DIR__, 2) . '/includes/service_context.php';
        require_once dirname(__DIR__, 2) . '/includes/services/tickets.php';
        // No analyst is acting: actor 0, recorded with no analyst on the trail.
        // The scope is the workflow's company, so the service refuses another's too.
        $scope = self::companyGuardOn($conn) ? [self::$ctxWorkflowTenant] : null;
        $ctx = new ActorContext(0, $scope, 'workflow', 'en', 'Workflow');
        try {
            TicketsService::updateTicket($conn, $ctx, $ticketId, [$column => $valueId], true);
        } catch (ServiceError $e) {
            // 'No fields to update' never happens (one is always sent); anything
            // else is the service's own reason, which is the useful message.
            throw new Exception($e->getMessage());
        }
        return ['ticket_id' => $ticketId, $arg => $valueId, $what . '_name' => $name];
    }

    /**
     * set_ticket_field (GH #278): sets one custom ticket field, through TicketsService::updateTicket() -
     * the save the reading pane and the REST API use - so the value is checked by the field's type, the
     * field must be one this ticket has (its company and type), and a change is recorded in the ticket's
     * history with no analyst against it. An empty value clears the field.
     *
     * No loop to fear: a custom-field-only change fires no workflow event, so a workflow cannot
     * trigger itself through this action.
     *
     * @param array $args  ticket_id, field_key (the field's stable key), value ({{merge codes}} allowed)
     * @param array $payload  the run's payload, for the {{merge codes}}
     * @writes ticket_field_values, ticket_audit - through TicketFieldsService::write()
     */
    private static function action_set_ticket_field(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        $key      = trim((string)($args['field_key'] ?? ''));
        $value    = self::argString($args, 'value', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        if ($key === '') throw new Exception('field_key is required');
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');

        require_once dirname(__DIR__, 2) . '/includes/service_context.php';
        require_once dirname(__DIR__, 2) . '/includes/services/tickets.php';
        $scope = self::companyGuardOn($conn) ? [self::$ctxWorkflowTenant] : null;
        $ctx = new ActorContext(0, $scope, 'workflow', 'en', 'Workflow');
        try {
            TicketsService::updateTicket($conn, $ctx, $ticketId, ['custom_fields' => [$key => $value]], true);
        } catch (ServiceError $e) {
            throw new Exception($e->getMessage());   // the service's own reason - the useful message
        }
        return ['ticket_id' => $ticketId, 'field_key' => $key, 'value' => $value];
    }

    /**
     * The custom ticket fields for the Set a ticket field picker: [{id: field_key, label}]. A field
     * that belongs to one company says which, because two companies may use the same key.
     */
    private static function ticketCustomFieldLookup(): array
    {
        try {
            $conn = connectToDatabase();
            $rows = $conn->query("SELECT f.field_key, f.label, t.name AS company FROM ticket_fields f
                                    LEFT JOIN tenants t ON t.id = f.tenant_id
                                   WHERE f.is_deleted = 0 ORDER BY f.display_order, f.label")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];   // before Database Verify has made the table
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (string)$r['field_key'], 'label' => $r['label'] . ($r['company'] !== null ? ' (' . $r['company'] . ')' : '')];
        }
        return $out;
    }

    /**
     * attach_checklist: copies each chosen checklist template, with its items,
     * onto the ticket, skipping templates already attached. No templates chosen
     * is a skip, not an error.
     *
     * @param array $args  the action's args: ticket_id, template_ids (array or comma-separated)
     * @param array $payload  the run's payload, for the {{merge codes}}
     * @writes ticket_checklists, ticket_checklist_items - the attached copies
     */
    private static function action_attach_checklist(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');

        $templateIds = $args['template_ids'] ?? [];
        if (is_string($templateIds)) {
            $templateIds = array_filter(array_map('trim', explode(',', $templateIds)));
        }
        if (!is_array($templateIds) || empty($templateIds)) {
            return ['skipped' => true, 'reason' => 'No checklist templates selected', 'ticket_id' => $ticketId];
        }

        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        $attached = [];
        $notAttached = [];

        foreach ($templateIds as $tplIdRaw) {
            $tplId = (int)$tplIdRaw;
            if ($tplId <= 0) continue;
            self::assertSharedOrRunCompany($conn, 'checklist_templates', $tplId, 'checklist template');

            // A checklist made tasks-only AFTER the workflow was saved (the picker offers ticket
            // and both only). Skip it with a note rather than fail the run, so the other
            // checklists and the later actions still happen - the note puts the run on the
            // Watchtower Workflows card, so somebody finds out and fixes the workflow.
            $sc = $conn->prepare("SELECT title, scope FROM checklist_templates WHERE id = ?");
            $sc->execute([$tplId]);
            $scRow = $sc->fetch(PDO::FETCH_ASSOC);
            if ($scRow && (string)$scRow['scope'] === 'task') {
                $notAttached[] = (string)$scRow['title'];
                continue;
            }

            // GH #271: the one copy of "attach a template", shared with the ticket
            // panel and tasks - so steps keep their descriptions and results. It
            // skips a template already on the ticket, and records no analyst: this
            // used to write created_by_id 1, naming analyst #1 for every attach.
            require_once __DIR__ . '/../../includes/services/checklists.php';
            try {
                $chkId = ChecklistsService::attachTemplateToTicket($conn,
                    new ActorContext(0, null, 'workflow', 'en', 'Workflow'), $ticketId, $tplId, true);
            } catch (ServiceError $e) {
                if ($e->kind === 'not_found') continue;   // a template deleted since the workflow was saved
                throw $e;
            }
            if ($chkId === null) continue;   // already attached
            $t = $conn->prepare("SELECT title FROM checklist_templates WHERE id = ?");
            $t->execute([$tplId]);
            $attached[] = (string)$t->fetchColumn();
        }

        $out = [
            'ticket_id'      => $ticketId,
            'attached_count' => count($attached),
            'checklists'     => $attached
        ];
        if ($notAttached) {
            $out['not_attached'] = $notAttached;
            $out['attention'] = 'Not attached - for tasks only, so it cannot go on a ticket: "'
                . implode('", "', $notAttached) . '". Change the workflow, or make the checklist for tickets too.';
            if (!$attached) $out['skipped'] = true;
        }
        return $out;
    }

    /**
     * log_message: puts the rendered message into the run's step log and changes nothing else.
     *
     * @param array $args  the action's args: message
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function action_log_message(array $args, array $payload): array
    {
        $message = self::argString($args, 'message', $payload);
        // Variables in the form {{ticket.id}} are resolved by argString().
        return ['message' => $message];
    }

    /**
     * set_ticket_status: writes the ticket's status directly, stamping or
     * clearing closed_datetime.
     *
     * Closing applies the same gates as an analyst closing it - mandatory SOP
     * steps and mandatory fields - and the action fails when they block.
     *
     * @param array $args  the action's args: ticket_id, status_id
     * @param array $payload  the run's payload, for the {{merge codes}}
     * @writes tickets(status_id, closed_datetime, updated_datetime)
     */
    private static function action_set_ticket_status(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        $statusId = self::argInt($args, 'status_id', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        if (!$statusId) throw new Exception('status_id is required');
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        $sLookup = $conn->prepare("SELECT name, is_closed FROM ticket_statuses WHERE id = ? LIMIT 1");
        $sLookup->execute([$statusId]);
        $sRow = $sLookup->fetch(PDO::FETCH_ASSOC);
        if (!$sRow) throw new Exception("Unknown status_id: {$statusId}");

        // The closure rules. This action writes the status itself rather than
        // going through TicketsService::updateTicket(), so the two close gates
        // that live there - mandatory SOP steps and mandatory fields - have to be
        // called here too, or a workflow closes tickets an analyst could not.
        // Under 'block' the action fails with the reason, and the run records it.
        $cur = $conn->prepare(
            "SELECT t.*, ts.is_closed AS status_is_closed
               FROM tickets t LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
              WHERE t.id = ?"
        );
        $cur->execute([$ticketId]);
        $curRow = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$curRow) throw new Exception("Unknown ticket_id: {$ticketId}");
        $closing = (int)$sRow['is_closed'] === 1 && (int)($curRow['status_is_closed'] ?? 0) !== 1;
        $closeTenant = $curRow['tenant_id'] !== null ? (int)$curRow['tenant_id'] : null;
        $emptyOnClose = [];
        if ($closing) {
            require_once dirname(__DIR__, 2) . '/includes/service_context.php';
            require_once dirname(__DIR__, 2) . '/includes/services/mandatory_fields.php';
            require_once dirname(__DIR__, 2) . '/includes/services/checklists.php';
            ChecklistsService::assertClosureAllowed($conn, $ticketId, $closeTenant);
            $emptyOnClose = MandatoryFieldsService::missing($conn, $closeTenant, $curRow);
            MandatoryFieldsService::assertClosureAllowed($conn, $closeTenant, $emptyOnClose);
        }

        // Mirror assign_ticket.php's closure handling — when the new status
        // is_closed, stamp closed_datetime if it's not already set; when
        // reopening, clear it. Idempotent if the status hasn't actually
        // changed.
        $sets = ['status_id = ?', 'updated_datetime = UTC_TIMESTAMP()'];
        $params = [$statusId];
        require_once dirname(__DIR__, 2) . '/includes/ticket_status_since.php';
        // GH #504 - only when the status really changes, so re-setting the same one does not restart a wait.
        if (ticketStatusSinceReady($conn) && (int)($curRow['status_id'] ?? 0) !== (int)$statusId) {
            $sets[] = 'status_changed_datetime = UTC_TIMESTAMP()';
        }
        if ((int)$sRow['is_closed']) {
            $sets[] = 'closed_datetime = COALESCE(closed_datetime, UTC_TIMESTAMP())';
        } else {
            $sets[] = 'closed_datetime = NULL';
        }
        $params[] = $ticketId;
        $conn->prepare('UPDATE tickets SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);

        // GH #562: the status may snooze (or leaving it wake) - the same rule as on screen.
        require_once dirname(__DIR__, 2) . '/includes/ticket_status_snooze.php';
        ticketStatusSnoozeAfterChange($conn, $ticketId, isset($curRow['status_id']) ? (int)$curRow['status_id'] : null, (int)$statusId, 0);

        if ($closing) {
            // No analyst is acting: actor 0, which the two services record as a
            // 'Workflow Note' audit entry rather than an analyst's internal note.
            $wfCtx = new ActorContext(0, null, 'workflow');
            ChecklistsService::recordClosureOverride($conn, $wfCtx, $ticketId, $closeTenant);
            MandatoryFieldsService::afterClosure($conn, $wfCtx, $ticketId, $closeTenant, $emptyOnClose);
        }
        return ['ticket_id' => $ticketId, 'status_id' => $statusId, 'status_name' => $sRow['name']];
    }

    /**
     * set_ticket_priority: sets the ticket's priority after checking the priority id exists.
     *
     * @param array $args  the action's args: ticket_id, priority_id
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function action_set_ticket_priority(array $args, array $payload): array
    {
        $ticketId   = self::argInt($args, 'ticket_id', $payload);
        $priorityId = self::argInt($args, 'priority_id', $payload);
        if (!$ticketId)   throw new Exception('ticket_id is required');
        if (!$priorityId) throw new Exception('priority_id is required');
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        $pLookup = $conn->prepare('SELECT name FROM ticket_priorities WHERE id = ? LIMIT 1');
        $pLookup->execute([$priorityId]);
        $pRow = $pLookup->fetch(PDO::FETCH_ASSOC);
        if (!$pRow) throw new Exception("Unknown priority_id: {$priorityId}");
        // The ticket's company's priorities (#320): its own and the shared ones it has not hidden.
        require_once dirname(__DIR__, 2) . '/includes/ticket_priorities.php';
        $t = $conn->prepare('SELECT tenant_id FROM tickets WHERE id = ?');
        $t->execute([$ticketId]);
        $tenant = $t->fetchColumn();
        $usable = array_column(ticketPrioritiesFor($conn, $tenant === false || $tenant === null ? null : (int)$tenant, false), 'id');
        if (!in_array($priorityId, $usable, true)) {
            throw new Exception("Priority {$priorityId} is not one this ticket can have - it belongs to another company or is hidden.");
        }
        $conn->prepare('UPDATE tickets SET priority_id = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?')
             ->execute([$priorityId, $ticketId]);
        return ['ticket_id' => $ticketId, 'priority_id' => $priorityId, 'priority_name' => $pRow['name']];
    }

    /**
     * set_ticket_origin (discussion #568): sets the ticket's origin - an active one that is
     * shared or belongs to the ticket's own company, as the ticket form offers.
     *
     * @param array $args  the action's args: ticket_id, origin_id
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function action_set_ticket_origin(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        $originId = self::argInt($args, 'origin_id', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        if (!$originId) throw new Exception('origin_id is required');
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        $t = $conn->prepare('SELECT tenant_id FROM tickets WHERE id = ?');
        $t->execute([$ticketId]);
        $tenant = $t->fetchColumn();
        $o = $conn->prepare('SELECT name FROM ticket_origins WHERE id = ? AND COALESCE(is_active, 1) = 1 AND (tenant_id IS NULL OR tenant_id <=> ?)');
        $o->execute([$originId, $tenant === false || $tenant === null ? null : (int)$tenant]);
        $name = $o->fetchColumn();
        if ($name === false) throw new Exception("Origin {$originId} is not one this ticket can have - it is inactive or belongs to another company.");
        $conn->prepare('UPDATE tickets SET origin_id = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?')->execute([$originId, $ticketId]);
        return ['ticket_id' => $ticketId, 'origin_id' => $originId, 'origin_name' => (string)$name];
    }

    /**
     * assign_ticket: sets both the assigned analyst and the owner of the ticket to one analyst, so the two stay in step.
     *
     * @param array $args  the action's args: ticket_id, analyst_id
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function action_assign_ticket(array $args, array $payload): array
    {
        $ticketId  = self::argInt($args, 'ticket_id', $payload);
        $analystId = self::argInt($args, 'analyst_id', $payload);
        if (!$ticketId)  throw new Exception('ticket_id is required');
        if (!$analystId) throw new Exception('analyst_id is required');
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        self::assertAnalystReachesRunCompany($conn, $analystId);
        $aLookup = $conn->prepare('SELECT full_name FROM analysts WHERE id = ? LIMIT 1');
        $aLookup->execute([$analystId]);
        $aRow = $aLookup->fetch(PDO::FETCH_ASSOC);
        if (!$aRow) throw new Exception("Unknown analyst_id: {$analystId}");
        // Mirror assign_ticket.php's explicit-analyst branch — set BOTH
        // assigned_analyst_id and owner_id so the detail-pane Owner field
        // stays in sync.
        $conn->prepare('UPDATE tickets SET assigned_analyst_id = ?, owner_id = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?')
             ->execute([$analystId, $analystId, $ticketId]);
        return ['ticket_id' => $ticketId, 'analyst_id' => $analystId, 'analyst_name' => $aRow['full_name']];
    }

    /**
     * assign_ticket_replier (GH #560): assign_ticket, with the analyst taken from the run -
     * the one whose reply fired "An analyst replied to a ticket". Any other trigger has no
     * replier, and the action fails saying so rather than guessing.
     */
    private static function action_assign_ticket_replier(array $args, array $payload): array
    {
        $analystId = (int)($payload['analyst_id'] ?? 0);
        if ($analystId <= 0) throw new Exception('No analyst replied in this run - use this action with the trigger "An analyst replied to a ticket".');
        return self::action_assign_ticket(['ticket_id' => $args['ticket_id'] ?? '{{ticket.id}}', 'analyst_id' => (string)$analystId], $payload);
    }

    /**
     * assign_ticket_department_team (GH #560, answer 4): the ticket's department's Default
     * team (departments.default_team_id). No department, or no default team, is not a
     * failure - it is "nothing to do", and the run says so.
     */
    private static function action_assign_ticket_department_team(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        try {
            $s = $conn->prepare('SELECT d.default_team_id FROM tickets t JOIN departments d ON d.id = t.department_id WHERE t.id = ?');
            $s->execute([$ticketId]);
            $teamId = (int)$s->fetchColumn();
        } catch (Throwable) {
            $teamId = 0;   // before Database Verification: no default teams yet
        }
        if ($teamId <= 0) return ['ticket_id' => $ticketId, 'skipped' => 'The ticket\'s department has no default team'];
        return self::action_ticket_field(['ticket_id' => (string)$ticketId, 'team_id' => (string)$teamId], $payload, 'team_id', 'assigned_team_id', 'team');
    }

    /**
     * snooze_ticket (GH #560 Part C): snoozeTicket(), the right-click snooze's own code.
     * 'until_reply' sleeps until the requester replies or the days run out (blank days =
     * the snooze ceiling); 'days' sleeps that many days - a reply still wakes it, as
     * every snooze does.
     */
    private static function action_snooze_ticket(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        $mode = ($args['mode'] ?? 'until_reply') === 'days' ? 'days' : 'until_reply';
        $days = self::argInt($args, 'days', $payload);
        require_once dirname(__DIR__, 2) . '/includes/ticket_snooze.php';
        if ($mode === 'days' && $days <= 0) throw new Exception('days is required');
        if ($days <= 0) $days = SNOOZE_MAX_DAYS;
        $days = min($days, SNOOZE_MAX_DAYS);
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        $until = gmdate('Y-m-d H:i:s', time() + $days * 86400);
        snoozeTicket($conn, $ticketId, 0, $until, $mode === 'days' ? "Snoozed by a workflow for $days days" : 'Waiting for the requester (workflow)');
        return ['ticket_id' => $ticketId, 'snoozed_until' => $until];
    }

    /**
     * add_ticket_note: adds the rendered note to the ticket's audit trail as a
     * "Workflow Note" with no analyst.
     *
     * @param array $args  the action's args: ticket_id, note
     * @param array $payload  the run's payload, for the {{merge codes}}
     * @writes ticket_audit
     */
    private static function action_add_ticket_note(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        $note     = self::argString($args, 'note', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        if ($note === '') throw new Exception('note is required');
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');

        // GH #268: a REAL note, in the ticket's Notes, written by System (analyst_id
        // NULL - possible since GH #281). Internal unless shared with the requester.
        //
        // TRAP: no ticket.note_added is dispatched for it. A workflow that adds a note
        // whenever a note is added would otherwise trigger itself until the chain
        // depth stopped it - and nobody needs a bell for a workflow's own note.
        if (($args['write_to'] ?? '') === 'note') {
            $shared = self::argBool($args, 'shared', $payload, false);
            try {
                $conn->prepare(
                    "INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal, created_datetime)
                     VALUES (?, NULL, ?, ?, UTC_TIMESTAMP())"
                )->execute([$ticketId, $note, $shared ? 0 : 1]);
                $noteId = (int)$conn->lastInsertId();
                $conn->prepare("UPDATE tickets SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$ticketId]);
                return ['ticket_id' => $ticketId, 'note_id' => $noteId, 'written_as' => 'note', 'shared' => $shared, 'note_length' => strlen($note)];
            } catch (PDOException $e) {
                // Before Database Verify, a note cannot be written with no author.
                // The note still lands - in the history, as before - and the run says so.
                $fellBack = $e->getMessage();
            }
        }

        // History only: the ticket's audit trail, as this action always wrote it.
        // analyst_id NULL marks it as written by the workflow engine.
        $conn->prepare(
            "INSERT INTO ticket_audit (ticket_id, analyst_id, field_name, old_value, new_value, created_datetime)
             VALUES (?, NULL, 'Workflow Note', NULL, ?, UTC_TIMESTAMP())"
        )->execute([$ticketId, $note]);
        return ['ticket_id' => $ticketId, 'written_as' => 'history', 'note_length' => strlen($note)]
             + (isset($fellBack) ? ['fell_back' => 'Run Database Verify to write real notes: ' . $fellBack] : []);
    }

    /**
     * send_email: sends an email from the ticket's mailbox or a chosen one,
     * through Microsoft Graph, Gmail or SMTP depending on the mailbox.
     *
     * The recipient defaults to the ticket's requester. With a ticket the
     * subject carries the SDREF tag and the body the reply marker, and the sent
     * copy is filed on the ticket; without one it is a plain styled email. A
     * confidential ticket's email to anyone but its requester or an analyst is
     * skipped. Every send, or failed send, is written to the email log.
     *
     * @param array $args  the action's args: ticket_id or mailbox_id, subject, body, to (blank = the requester)
     * @param array $payload  the run's payload, for the {{merge codes}} and the ticket's confidentiality
     */
    private static function action_send_email(array $args, array $payload): array
    {
        $ticketId  = self::argInt($args, 'ticket_id',  $payload);
        $mailboxId = self::argInt($args, 'mailbox_id', $payload);
        $subject   = self::argString($args, 'subject', $payload);
        // Discussion #451. TRAP: whether the body is HTML is decided from the TEMPLATE, never the
        // rendered result - a requester's reply that says "<b>" must not turn a plain-text email
        // into HTML. In an HTML template the reply's text goes in escaped, its lines kept.
        $bodyTmpl  = (string)($args['body'] ?? '');
        $bodyHtml  = strip_tags($bodyTmpl) !== $bodyTmpl;
        $body      = self::argString($args, 'body',    self::emailBodyVars($payload, $bodyHtml));
        $to        = self::argString($args, 'to',      $payload);
        // A ticket OR a mailbox. The ticket was the only way in until forms
        // needed to acknowledge a submission — there is no ticket at that point,
        // and "we couldn't work out which mailbox to send from" is not a useful
        // thing to tell somebody who is simply confirming a form was received.
        if (!$ticketId && !$mailboxId) {
            throw new Exception('Either a ticket or a mailbox to send from is required');
        }
        if ($subject === '')   throw new Exception('subject is required');
        if ($body === '')      throw new Exception('body is required');

        // Reuse template_email.php's helpers — they handle mailbox lookup,
        // token refresh, Graph / Gmail dispatch, and saving the sent email
        // to the emails table for the threading SDREF marker. We're sending
        // ad-hoc content (not an ITSM template), but the plumbing is the same.
        require_once dirname(dirname(__DIR__)) . '/includes/template_email.php';
        require_once dirname(dirname(__DIR__)) . '/includes/email_log.php';

        $conn = connectToDatabase();

        // The ticket is now optional, so everything derived from it is too.
        $merge = null;
        $ticketRef = '';
        if ($ticketId) self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        if ($mailboxId) self::assertSharedOrRunCompany($conn, 'target_mailboxes', $mailboxId, 'mailbox');
        if ($ticketId) {
            $merge = buildTicketMergeData($conn, $ticketId);
            if (!$merge) throw new Exception("Ticket not found: {$ticketId}");
            $ticketRef = (string)($merge['ticket_reference'] ?? '');
        }

        // GH #502: who gets it, and in how many sends - see sendEmailRecipients().
        $rcpt = self::sendEmailRecipients($conn, $args, $payload, (int)$ticketId, $to, (string)($merge['requester_email'] ?? ''));
        if (isset($rcpt['skip'])) return ['skipped' => true, 'reason' => $rcpt['skip']];
        $recipient = $rcpt['recipient'];
        $batches   = $rcpt['batches'];
        if ($recipient === '') {
            throw new Exception($ticketId
                ? 'No recipient (and ticket has no requester email)'
                : 'No recipient — set one, e.g. {{submission.email}}');
        }

        // 🔴 A confidential ticket is emailed only to its requester or to analysts
        // (discussion #62) - never a manager, a list or an outside address, which
        // is who the flag keeps it from. Skipped like the tracker actions, so the
        // run log says why. The ticket can come from the payload as well as the
        // arg: a "send from this mailbox" email can still quote {{ticket.subject}}.
        require_once dirname(__DIR__, 2) . '/includes/ticket_sensitivity.php';
        $sensTicket = $ticketId ?: (int)($payload['ticket']['id'] ?? ($payload['ticket_id'] ?? 0));
        if ($sensTicket > 0 && !ticketEmailRecipientsAllowed($conn, $sensTicket, $recipient)) {
            return ['skipped' => true, 'reason' => TICKET_EMAIL_CONFIDENTIAL_SKIP, 'confidential' => true,
                    'ticket_id' => $sensTicket];
        }

        // GH #502: a send that fails before it starts - no mailbox, no token - is logged
        // too, against everyone it was for, then rethrown so the run is marked failed.
        // Without this only the send itself reached the email log, and "no failures"
        // there could mean "never got as far as sending".
        $mailbox = null;
        try {
            // An explicitly chosen mailbox wins over the ticket's own. On a ticket
            // that is usually not what you want, so the arg is left blank there; when
            // there is no ticket it is the only way to know who is sending.
            if ($mailboxId) {
                // 🔴 Decrypted, like every other mailbox read. The tenant id, client
                // secret, IMAP/SMTP logins and the address are stored encrypted, so the
                // raw row built a token URL with ciphertext for a tenant and Microsoft
                // answered 404 - "Failed to obtain a valid access token" on every send
                // from a chosen mailbox, while ticket replies from the same mailbox
                // worked. Reported by Abdullah31H in GH #216.
                $mb = $conn->prepare('SELECT * FROM target_mailboxes WHERE id = ?');
                $mb->execute([$mailboxId]);
                $mailbox = decryptMailboxRow($mb->fetch(PDO::FETCH_ASSOC) ?: null);
                if (!$mailbox) throw new Exception("Mailbox not found: {$mailboxId}");
            } else {
                $mailbox = templateGetMailboxForTicket($conn, $ticketId);
                if (!$mailbox) throw new Exception('Ticket has no associated mailbox — cannot send');
            }

            $provider  = MailboxProvider::fromMailbox($mailbox);
            $graphBase = '/me';
            $accessToken = null;

            // 🔴 A basic IMAP/SMTP mailbox has NO OAuth token and never will. Without
            // this branch it fell through to the Microsoft path below, which asked
            // templateGraphContext() for a token it could not possibly have and threw
            // "Failed to obtain a valid access token" — so a workflow that emails from
            // a basic mailbox failed every time, with a message pointing at OAuth.
            // template_email.php has had the equivalent branch all along; this one was
            // simply never given it. Reported by Kraleemil in GH #119.
            if ($provider === MailboxProvider::Imap) {
                require_once dirname(dirname(__DIR__)) . '/includes/mailbox_imap.php';
            } elseif ($provider === MailboxProvider::Google) {
                $tokenJson = preg_replace('/[\x00-\x1F\x7F]/', '', $mailbox['token_data'] ?? '');
                $tokenData = $tokenJson ? json_decode($tokenJson, true) : null;
                if (!$tokenData || !isset($tokenData['access_token'])) {
                    throw new Exception('Mailbox token is missing or invalid');
                }
                require_once dirname(dirname(__DIR__)) . '/includes/gmail.php';
                $accessToken = gmailGetValidAccessToken($conn, $mailbox, $tokenData);
                if (!$accessToken) throw new Exception('Failed to obtain a valid access token');
            } else {
                // Microsoft: templateGraphContext() picks the token source AND the send
                // endpoint from auth_mode. An app-only mailbox has no stored token until it
                // mints one, so there is deliberately no token_data check in front of this.
                $graph = templateGraphContext($conn, $mailbox);
                if (!$graph) throw new Exception('Failed to obtain a valid access token');
                $accessToken = $graph['token'];
                $graphBase   = $graph['base'];
                if (!$accessToken) throw new Exception('Failed to obtain a valid access token');
            }
        } catch (Throwable $e) {
            foreach ($batches as $batch) {
                // The subject as a real send would log it, so the rows of one email match.
                emailLogFailed($conn, $mailbox, 'workflow', $batch, $ticketRef !== '' ? "[SDREF:{$ticketRef}] {$subject}" : $subject, $e->getMessage(), $ticketId ?: null);
            }
            throw $e;
        }
        // ⚠️ The token check moved INTO the two OAuth branches. Left where it was,
        // it would fire for the IMAP path, which legitimately has no token at all.

        $fullSubject = $ticketRef !== '' ? "[SDREF:{$ticketRef}] {$subject}" : $subject;
        // With a ticket, the reply marker is what threads a reply back onto it.
        // Without one there is nothing to thread to, and printing "please reply
        // above this line" over an empty SDREF would invite a reply that lands
        // nowhere — so a standalone email gets the styling and not the marker.
        $fullBody = $ticketRef !== ''
            ? buildTemplateEmailBody($body, $ticketRef, $bodyHtml)
            : self::plainEmailBody($body, $bodyHtml);

        // GH #502: every batch is TRIED, even after one fails - a bad address for one
        // team member must not stop the rest hearing about the ticket. Each outcome is
        // logged on its own row (like the SLA route), and the run still FAILS at the
        // end, naming who missed out, so it reaches the run history and Watchtower's
        // Workflows tile - the same places every other failed workflow is surfaced.
        $failed = [];
        $sentAny = false;
        foreach ($batches as $batch) {
            try {
                if ($provider === MailboxProvider::Imap) {
                    // SMTP, using this mailbox's own sending credentials (or the IMAP
                    // ones when it has none). HTML body, no attachments — the same
                    // parity note as the reply path in send_email.php. A list is split there.
                    imapSmtpSend($mailbox, $batch, '', $fullSubject, $fullBody);
                } elseif ($provider === MailboxProvider::Google) {
                    $fromAddress = $mailbox['target_mailbox'] ?? '';
                    gmailSendEmail($accessToken, $batch, $fullSubject, $fullBody, $fromAddress);   // splits a list itself
                } else {
                    // GH #502: Graph takes one recipient object per address - a comma list in
                    // one address was never valid, so a team goes in as a list.
                    $message = [
                        'message' => [
                            'subject'      => $fullSubject,
                            'body'         => ['contentType' => 'HTML', 'content' => $fullBody],
                            'toRecipients' => array_map(fn($a) => ['emailAddress' => ['address' => $a]],
                                                        preg_split('/[,;]\s*/', $batch, -1, PREG_SPLIT_NO_EMPTY) ?: [$batch]),
                        ],
                        'saveToSentItems' => true,
                    ];
                    templateSendViaGraph($accessToken, $message, $graphBase);
                }
            } catch (Throwable $e) {
                // Log it; the run is failed below, after the other batches have had
                // their turn - the email log records the attempt, it does not swallow it.
                emailLogFailed($conn, $mailbox, 'workflow', $batch, $fullSubject, $e->getMessage(), $ticketId);
                $failed[] = ['to' => $batch, 'error' => $e->getMessage()];
                continue;
            }
            emailLogSent($conn, $mailbox, 'workflow', $batch, $fullSubject, $ticketId);
            $sentAny = true;
        }
        // Only a ticket has a conversation to file the sent copy against. The
        // email log above records the send either way, so a standalone message
        // is still auditable — it just isn't attached to anything. Filed when
        // anyone got it, even if someone else did not.
        if ($ticketId && $sentAny) {
            templateSaveSentEmail($conn, $ticketId, $mailbox, $recipient, $fullSubject, $body);
        }
        if ($failed) {
            throw new Exception(self::sendEmailFailureMessage($failed, count($batches)));
        }
        return ['ticket_id' => $ticketId, 'to' => $recipient, 'subject' => $subject];
    }

    /**
     * GH #502: the run's error when some sends failed. One send keeps the provider's
     * own message; several name who missed out (up to five) and say the rest went.
     *
     * @param array<int,array{to:string,error:string}> $failed  the sends that failed
     * @param int $total  how many sends were attempted
     */
    public static function sendEmailFailureMessage(array $failed, int $total): string
    {
        // One send (the usual case): the provider's own words, exactly as before #502.
        if ($total <= 1) return (string)($failed[0]['error'] ?? 'Email could not be sent');
        $who = array_map(fn($f) => $f['to'] . ' (' . $f['error'] . ')', array_slice($failed, 0, 5));
        $more = count($failed) > 5 ? ' and ' . (count($failed) - 5) . ' more' : '';
        $rest = count($failed) < $total ? ' - the others were sent' : '';
        return 'Email not sent to ' . count($failed) . ' of ' . $total . ': ' . implode('; ', $who) . $more
             . $rest . '. See Activity → Outbound on the mailbox in Tickets → Settings → Mailboxes.';
    }

    /**
     * GH #502: who a Send an email goes to, and in how many sends.
     *
     *   To given           those addresses (+ the team, when one is chosen)
     *   To blank, no team  the ticket's requester - as it always was
     *   To blank, a team   the team only: "tell the team a ticket arrived" is not also an
     *                      email to the person who raised it
     *
     * team_send '' sends ONE email to everyone (replies stay in one thread); 'each' sends a
     * separate copy to every address. Duplicates are dropped, case-insensitively.
     *
     * @return array{skip:string}|array{recipient:string,batches:string[]}
     */
    public static function sendEmailRecipients(PDO $conn, array $args, array $payload, int $ticketId, string $to, string $requesterEmail): array
    {
        $teamMode = (string)($args['team_mode'] ?? '');
        $teamEmails = [];
        if ($teamMode === 'ticket' || $teamMode === 'team') {
            $teamEmails = self::teamMemberEmails($conn, $teamMode, $ticketId, (int)self::argInt($args, 'team_id', $payload));
            if (!$teamEmails && $to === '') {
                return ['skip' => $teamMode === 'ticket'
                    ? 'The ticket has no team, or nobody in it has an email address'
                    : 'Nobody in the chosen team has an email address'];
            }
        } else {
            $teamMode = '';
        }
        $recipient = $to !== '' ? $to : ($teamMode !== '' ? '' : $requesterEmail);
        if ($teamEmails) {
            $seen = [];
            $list = [];
            foreach (array_merge(preg_split('/[,;]\s*/', $recipient, -1, PREG_SPLIT_NO_EMPTY) ?: [], $teamEmails) as $a) {
                $a = trim($a);
                if ($a === '' || isset($seen[strtolower($a)])) continue;
                $seen[strtolower($a)] = true;
                $list[] = $a;
            }
            $recipient = implode(', ', $list);
        }
        $batches = ($teamEmails && ($args['team_send'] ?? '') === 'each')
            ? (preg_split('/[,;]\s*/', $recipient, -1, PREG_SPLIT_NO_EMPTY) ?: [])
            : [$recipient];
        return ['recipient' => $recipient, 'batches' => $batches];
    }

    /**
     * GH #502: the email addresses of a team's active members - the ticket's team ('ticket') or
     * the one chosen on the action ('team'). Members with no address are left out; an empty
     * list means there is nobody to tell, which the caller reports as a skip.
     *
     * @param string $mode  'ticket' or 'team'
     * @param int $ticketId  the ticket, for 'ticket'
     * @param int $teamId  the chosen team, for 'team'
     * @return string[]
     */
    private static function teamMemberEmails(PDO $conn, string $mode, int $ticketId, int $teamId): array
    {
        if ($mode === 'ticket') {
            if (!$ticketId) return [];
            $s = $conn->prepare('SELECT assigned_team_id FROM tickets WHERE id = ?');
            $s->execute([$ticketId]);
            $teamId = (int)$s->fetchColumn();
        }
        if ($teamId <= 0) return [];
        $s = $conn->prepare("SELECT DISTINCT a.email FROM analyst_teams at
                               JOIN analysts a ON a.id = at.analyst_id
                              WHERE at.team_id = ? AND a.is_active = 1 AND a.email IS NOT NULL AND a.email <> ''
                              ORDER BY a.email");
        $s->execute([$teamId]);
        return array_values(array_filter(array_map('trim', $s->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Discussion #451: the payload an email BODY is rendered from. In an HTML template the reply's
     * text fields go in escaped with their line breaks kept, so what the requester typed can only
     * ever be text. A plain-text template is escaped whole afterwards, so it needs nothing here.
     *
     * @param array $payload  the run's payload
     * @param bool $isHtml  whether the body TEMPLATE is HTML
     */
    private static function emailBodyVars(array $payload, bool $isHtml): array
    {
        if (!$isHtml || !isset($payload['reply']) || !is_array($payload['reply'])) return $payload;
        foreach (['body', 'new_text', 'subject', 'from_name', 'from'] as $k) {
            if (isset($payload['reply'][$k]) && is_string($payload['reply'][$k])) {
                $payload['reply'][$k] = nl2br(htmlspecialchars($payload['reply'][$k], ENT_QUOTES, 'UTF-8'));
            }
        }
        return $payload;
    }

    /**
     * The house email styling, without the reply marker.
     *
     * Mirrors buildTemplateEmailBody()'s wrapper so a standalone message looks
     * like every other email FreeITSM sends; it just omits the trailer that only
     * means something when there is a ticket to reply onto.
     *
     * @param string $bodyContent  the email body; plain text is escaped and its line breaks kept, HTML is used as it is
     * @param ?bool $isHtml  whether the TEMPLATE was HTML (discussion #451); null works it out from $bodyContent
     */
    private static function plainEmailBody(string $bodyContent, ?bool $isHtml = null): string
    {
        if ($isHtml === null) $isHtml = strip_tags($bodyContent) !== $bodyContent;
        if (!$isHtml) {
            $bodyContent = nl2br(htmlspecialchars($bodyContent, ENT_QUOTES, 'UTF-8'));
        }
        return '<div style="font-family: Arial, sans-serif; color: #333; line-height: 1.6;">'
             . $bodyContent
             . '</div>';
    }

    /**
     * create_task: creates a task, optionally linked to a ticket, using the
     * default status and priority when none is chosen and placing it at the end
     * of its board column.
     *
     * @param array $args  the action's args: title, description, status_id, priority_id, assignee_id, ticket_id
     * @param array $payload  the run's payload, for the {{merge codes}}
     * @writes tasks
     */
    private static function action_create_task(array $args, array $payload): array
    {
        $title       = self::argString($args, 'title',       $payload);
        $description = self::argString($args, 'description', $payload);
        $statusId    = self::argInt($args, 'status_id',   $payload);
        $priorityId  = self::argInt($args, 'priority_id', $payload);
        $assigneeId  = self::argInt($args, 'assignee_id', $payload);
        $ticketId    = self::argInt($args, 'ticket_id',   $payload);
        if ($title === '') throw new Exception('title is required');
        // GH #570: an optional due date - a real date or nothing, never a guess.
        $dueDate = self::argString($args, 'due_date', $payload);
        if ($dueDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($dueDate, 0, 10))) throw new Exception('due_date must be a date (YYYY-MM-DD)');
        $dueDate = $dueDate !== '' ? substr($dueDate, 0, 10) : null;

        $conn = connectToDatabase();
        if ($ticketId) self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        if ($assigneeId) self::assertAnalystReachesRunCompany($conn, $assigneeId);
        // GH #209. The task's company. It stored none, so every workflow task
        // landed in the Default company whoever it was for. Now: a company's own
        // workflow's company, else the linked ticket's, else the event's.
        $taskTenant = null;
        if (self::companyGuardOn($conn)) {
            $taskTenant = self::$ctxWorkflowTenant;
        } elseif (isMultiTenant($conn)) {
            if ($ticketId) {
                $tt = $conn->prepare('SELECT tenant_id FROM tickets WHERE id = ?');
                $tt->execute([$ticketId]);
                $v = $tt->fetchColumn();
                if ($v !== false && $v !== null) $taskTenant = (int)$v;
            }
            if ($taskTenant === null) $taskTenant = self::$ctxEventTenant;
        }
        // Fill in default status / priority when the user didn't pick one,
        // so the resulting task lands somewhere sensible on the board.
        if (!$statusId) {
            $s = $conn->query("SELECT id FROM task_statuses WHERE is_default = 1 LIMIT 1")->fetchColumn();
            if (!$s) $s = $conn->query("SELECT id FROM task_statuses ORDER BY display_order, id LIMIT 1")->fetchColumn();
            $statusId = $s ? (int)$s : null;
        }
        if (!$priorityId) {
            $p = $conn->query("SELECT id FROM task_priorities WHERE is_default = 1 LIMIT 1")->fetchColumn();
            $priorityId = $p ? (int)$p : null;
        }
        // Append to the end of the destination column's board (same
        // calculation api/tasks/save.php does on create).
        $boardPos = 0;
        if ($statusId) {
            $posStmt = $conn->prepare("SELECT COALESCE(MAX(board_position), -1) + 1 FROM tasks WHERE status_id = ? AND parent_task_id IS NULL");
            $posStmt->execute([$statusId]);
            $boardPos = (int)$posStmt->fetchColumn();
        }
        // tasks.created_by_id is NOT NULL, and has been since Tasks shipped: this
        // INSERT stored NULL, so "Create a task" failed on every install with
        // "Column 'created_by_id' cannot be null". Nobody is acting, so the task is
        // credited to whoever made the workflow - or, for a form's own actions or a
        // workflow whose author has gone, the first active administrator.
        $createdBy = null;
        if (self::$ctxWorkflowId) {
            $cb = $conn->prepare('SELECT w.created_by FROM workflows w JOIN analysts a ON a.id = w.created_by WHERE w.id = ?');
            $cb->execute([(int)self::$ctxWorkflowId]);
            $createdBy = $cb->fetchColumn() ?: null;
        }
        if (!$createdBy) {
            $createdBy = $conn->query('SELECT id FROM analysts WHERE is_admin = 1 AND COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: null;
        }
        if (!$createdBy) throw new Exception('There is no active administrator to credit the task to');
        $conn->prepare(
            "INSERT INTO tasks (title, description, status_id, priority_id,
                                assigned_analyst_id, ticket_id, board_position, created_by_id,
                                created_datetime, updated_datetime, tenant_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?)"
        )->execute([
            $title,
            $description !== '' ? $description : null,
            $statusId,
            $priorityId,
            $assigneeId,
            $ticketId,
            $boardPos,
            (int)$createdBy,
            $taskTenant,
        ]);
        $newId = (int)$conn->lastInsertId();
        if ($dueDate !== null) $conn->prepare("UPDATE tasks SET due_date = ? WHERE id = ?")->execute([$dueDate, $newId]);
        // GH #570: a task made by a contract's event (the notice deadline) is linked to the
        // contract, as one made by a ticket's event is linked to the ticket - it shows on the
        // contract's Tasks and the contract shows on the task.
        $fromContract = (int)($payload['contract']['id'] ?? 0);
        if ($fromContract > 0) {
            require_once dirname(__DIR__, 2) . '/includes/db_errors.php';
            try {
                $conn->prepare("UPDATE tasks SET contract_id = ? WHERE id = ? AND EXISTS (SELECT 1 FROM contracts WHERE id = ?)")->execute([$fromContract, $newId, $fromContract]);
            } catch (PDOException $e) {
                if (!dbErrorIsUnknownColumn($e)) throw $e;
            }
        }
        // GH #426: a task a form's "What happens next" made remembers the request
        // (submission) it came from, as a raised ticket does (form_submissions.ticket_id).
        // Only when the run is about a submission, and once Database Verification has
        // added the column; a task made any other way has none.
        $fromSubmission = (int)($payload['submission']['id'] ?? 0);
        if ($fromSubmission > 0) {
            require_once dirname(__DIR__, 2) . '/includes/db_errors.php';
            try {
                $conn->prepare("UPDATE tasks SET source_submission_id = ? WHERE id = ?")->execute([$fromSubmission, $newId]);
            } catch (PDOException $e) {
                if (!dbErrorIsUnknownColumn($e)) throw $e;
            }
            // #625: the files attached on the form become the task's documents (the same
            // documents, linked - questions that say "copy", the default). Best effort.
            try {
                require_once dirname(__DIR__, 2) . '/includes/form_files.php';
                formFilesLinkTo($conn, $fromSubmission, 'task', $newId);
            } catch (Throwable $e) {
                error_log('Form files onto task ' . $newId . ': ' . $e->getMessage());
            }
        }
        // Global Search: this INSERT bypasses TasksService, so it indexes the task itself.
        require_once __DIR__ . '/../../includes/search/records.php';
        searchIndexRecordSafe($conn, SEARCH_SOURCE_TASK, $newId);
        return [
            'task_id'     => $newId,
            'title'       => $title,
            'status_id'   => $statusId,
            'priority_id' => $priorityId,
            'assignee_id' => $assigneeId,
            'ticket_id'   => $ticketId,
            'due_date'    => $dueDate,
            'contract_id' => $fromContract > 0 ? $fromContract : null,
        ];
    }

    // -----------------------------------------------------------------
    //  Actions that change a task (GH #274)
    // -----------------------------------------------------------------

    /**
     * Who a task action acts as: nobody - the workflow - recorded in the task's history
     * as "workflow". No company scope of its own: assertRecordInRunCompany() is the
     * boundary, as for tickets.
     */
    private static function taskActionContext(): ActorContext
    {
        require_once dirname(__DIR__, 2) . '/includes/service_context.php';
        require_once dirname(__DIR__, 2) . '/includes/services/tasks.php';
        $name = 'Workflow';
        if (self::$ctxWorkflowId) {
            try {
                $st = connectToDatabase()->prepare('SELECT name FROM workflows WHERE id = ?');
                $st->execute([(int)self::$ctxWorkflowId]);
                $n = $st->fetchColumn();
                if ($n) $name = 'Workflow: ' . $n;
            } catch (Throwable) { /* the plain name will do */ }
        }
        return new ActorContext(0, null, 'workflow', 'en', mb_substr($name, 0, 100));
    }

    /** The purchase order an action names, checked to exist and to be in the run's company (7.0.0). */
    private static function poForAction(PDO $conn, array $args, array $payload): int
    {
        $poId = self::argInt($args, 'po_id', $payload);
        if (!$poId) throw new Exception('po_id is required');
        $st = $conn->prepare('SELECT 1 FROM purchase_orders WHERE id = ?');
        $st->execute([$poId]);
        if (!$st->fetchColumn()) throw new Exception("Unknown po_id: {$poId}");
        self::assertRecordInRunCompany($conn, 'purchase_orders', $poId, 'purchase order');
        return $poId;
    }

    /**
     * set_po_status (7.0.0): through PurchaseOrdersService::save(), so the approval rules
     * hold - a PO in approval, or locked after it, refuses and the step fails saying why.
     *
     * @param array $args  po_id, status_id
     * @writes purchase_orders, purchase_order_audit
     */
    private static function action_set_po_status(array $args, array $payload): array
    {
        $conn = connectToDatabase();
        require_once dirname(__DIR__, 2) . '/includes/services/purchase_orders.php';
        $poId = self::poForAction($conn, $args, $payload);
        $statusId = self::argInt($args, 'status_id', $payload);
        if (!$statusId) throw new Exception('status_id is required');
        $st = $conn->prepare('SELECT name FROM purchase_order_statuses WHERE id = ?');
        $st->execute([$statusId]);
        $name = $st->fetchColumn();
        if ($name === false) throw new Exception("Unknown status_id: {$statusId}");
        try {
            PurchaseOrdersService::save($conn, self::taskActionContext(), ['status_id' => $statusId], $poId);
        } catch (ServiceError $e) {
            throw new Exception($e->getMessage());
        }
        return ['po_id' => $poId, 'status_id' => $statusId, 'status_name' => (string)$name];
    }

    /**
     * link_po_to_ticket (7.0.0): through PurchaseOrdersService::addLink(); the ticket must be
     * in the run's company too.
     *
     * @param array $args  po_id, ticket_id
     * @writes purchase_order_links, purchase_order_audit
     */
    /**
     * set_shipment_state (#554): through LogisticsService::setState(), so the module's rules hold.
     * The shipment must exist and be in the run's company.
     *
     * @param array $args  shipment_id, state_id
     * @writes logistics_shipments, logistics_audit (and, on receipt, the assets)
     */
    private static function action_set_shipment_state(array $args, array $payload): array
    {
        $conn = connectToDatabase();
        require_once dirname(__DIR__, 2) . '/includes/services/logistics.php';
        $id = self::argInt($args, 'shipment_id', $payload);
        if (!$id) throw new Exception('shipment_id is required');
        $st = $conn->prepare('SELECT 1 FROM logistics_shipments WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetchColumn()) throw new Exception("Unknown shipment_id: {$id}");
        self::assertRecordInRunCompany($conn, 'logistics_shipments', $id, 'shipment');
        $stateId = self::argInt($args, 'state_id', $payload);
        if (!$stateId) throw new Exception('state_id is required');
        try {
            $s = LogisticsService::setState($conn, self::taskActionContext(), $id, $stateId);
        } catch (ServiceError $e) {
            throw new Exception($e->getMessage());
        }
        return ['shipment_id' => $id, 'state_id' => $stateId, 'state_name' => (string)$s['state_name']];
    }

    private static function action_link_po_to_ticket(array $args, array $payload): array
    {
        $conn = connectToDatabase();
        require_once dirname(__DIR__, 2) . '/includes/services/purchase_orders.php';
        $poId = self::poForAction($conn, $args, $payload);
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        if (!$ticketId) throw new Exception('ticket_id is required');
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        try {
            PurchaseOrdersService::addLink($conn, self::taskActionContext(), $poId, 'ticket', (string)$ticketId);
        } catch (ServiceError $e) {
            throw new Exception($e->getMessage());
        }
        return ['po_id' => $poId, 'ticket_id' => $ticketId];
    }

    /** The task the action names, checked to exist and to be in the run's company. */
    private static function taskForAction(PDO $conn, array $args, array $payload): int
    {
        $taskId = self::argInt($args, 'task_id', $payload);
        if (!$taskId) throw new Exception('task_id is required');
        $st = $conn->prepare('SELECT 1 FROM tasks WHERE id = ?');
        $st->execute([$taskId]);
        if (!$st->fetchColumn()) throw new Exception("Unknown task_id: {$taskId}");
        self::assertRecordInRunCompany($conn, 'tasks', $taskId, 'task');
        return $taskId;
    }

    /**
     * set_task_status: through TasksService::saveTask(), so completing obeys the task's
     * completion gate (a ServiceError becomes the step's failure) and fires
     * task.status_changed / task.completed like a change on screen.
     *
     * TRAP: a workflow on task.status_changed that sets a task status triggers itself;
     * the engine's re-entry guard (a workflow already running is refused) stops it.
     *
     * @param array $args  task_id, status_id
     * @writes tasks, task_audit, task_events
     */
    private static function action_set_task_status(array $args, array $payload): array
    {
        $conn = connectToDatabase();
        $taskId = self::taskForAction($conn, $args, $payload);
        $statusId = self::argInt($args, 'status_id', $payload);
        if (!$statusId) throw new Exception('status_id is required');
        $st = $conn->prepare('SELECT name FROM task_statuses WHERE id = ?');
        $st->execute([$statusId]);
        $name = $st->fetchColumn();
        if ($name === false) throw new Exception("Unknown status_id: {$statusId}");
        try {
            TasksService::saveTask($conn, self::taskActionContext(), ['id' => $taskId, 'status_id' => $statusId]);
        } catch (ServiceError $e) {
            throw new Exception($e->getMessage());
        }
        return ['task_id' => $taskId, 'status_id' => $statusId, 'status_name' => (string)$name];
    }

    /**
     * assign_task: the task's owner, through TasksService::saveTask() (task.assigned fires,
     * so the analyst is told). The analyst must be able to see the run's company.
     *
     * @param array $args  task_id, analyst_id
     * @writes tasks, task_audit
     */
    private static function action_assign_task(array $args, array $payload): array
    {
        $conn = connectToDatabase();
        $taskId = self::taskForAction($conn, $args, $payload);
        $analystId = self::argInt($args, 'analyst_id', $payload);
        if (!$analystId) throw new Exception('analyst_id is required');
        self::assertAnalystReachesRunCompany($conn, $analystId);
        $st = $conn->prepare('SELECT full_name FROM analysts WHERE id = ? AND COALESCE(is_active, 1) = 1');
        $st->execute([$analystId]);
        $name = $st->fetchColumn();
        if ($name === false) throw new Exception("Unknown or inactive analyst_id: {$analystId}");
        try {
            TasksService::saveTask($conn, self::taskActionContext(), ['id' => $taskId, 'assigned_analyst_id' => $analystId]);
        } catch (ServiceError $e) {
            throw new Exception($e->getMessage());
        }
        return ['task_id' => $taskId, 'analyst_id' => $analystId, 'analyst_name' => (string)$name];
    }

    /**
     * add_task_comment: a comment by System (task_comments.analyst_id NULL, possible since
     * GH #274's Database Verify), through TasksService::createComment() so task.comment_added
     * fires and everybody on the task is told.
     *
     * TRAP: a workflow on task.comment_added that adds a comment triggers itself; the
     * re-entry guard stops it after one comment.
     *
     * @param array $args  task_id, comment
     * @writes task_comments
     */
    private static function action_add_task_comment(array $args, array $payload): array
    {
        $conn = connectToDatabase();
        $taskId = self::taskForAction($conn, $args, $payload);
        $text = self::argString($args, 'comment', $payload);
        if (trim($text) === '') throw new Exception('comment is required');
        try {
            $id = TasksService::createComment($conn, self::taskActionContext(), $taskId, $text);
        } catch (ServiceError $e) {
            throw new Exception($e->getMessage());
        } catch (PDOException $e) {
            throw new Exception('Run System -> Database Verify so a workflow can write a comment with no author: ' . $e->getMessage());
        }
        return ['task_id' => $taskId, 'comment_id' => $id, 'comment_length' => mb_strlen($text)];
    }

    /**
     * A project proposal (3.3.0) - the rules are includes/projects/intake.php's.
     *
     * @param array $args  the action's args: name, summary, business_case, estimated_cost, estimated_benefit,
     *     target_end_date, methodology, priority, owner_analyst_id
     * @param array $payload  the run's payload, for the {{merge codes}} and passed on to projectCreateFromAction()
     */
    /**
     * The Template choices for open_jml_case: "chosen by the answers", then every
     * active template. Empty-handed (just the first) before Database Verification.
     */
    private static function jmlTemplateOptions(): array
    {
        $opts = [['value' => '', 'label' => 'Chosen by the answers (the templates\' rules)']];
        try {
            $rows = connectToDatabase()->query("SELECT id, kind, name FROM jml_templates WHERE is_active = 1 ORDER BY kind, display_order, name")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) $opts[] = ['value' => (string)$r['id'], 'label' => ucfirst($r['kind']) . ': ' . $r['name']];
        } catch (Throwable $e) { /* not set up yet */ }
        return $opts;
    }

    /**
     * open_jml_case: opens a Starters & leavers case from the run's form
     * submission - StartersService does the work (template choice, steps, answers).
     *
     * @param array $args  kind, template_id, person_name, person_email, effective_date, job_title, owner_analyst_id
     * @param array $payload  the run's payload; submission.id is the answers
     */
    private static function action_open_jml_case(array $args, array $payload): array
    {
        $a = ['kind' => (string)($args['kind'] ?? 'starter'), 'template_id' => (int)($args['template_id'] ?? 0) ?: null];
        foreach (['person_name', 'person_email', 'effective_date', 'job_title'] as $k) $a[$k] = self::argString($args, $k, $payload);
        $a['owner_analyst_id'] = self::argInt($args, 'owner_analyst_id', $payload);
        require_once __DIR__ . '/../../includes/starters/service.php';
        $conn = connectToDatabase();
        if (!empty($a['owner_analyst_id'])) self::assertAnalystReachesRunCompany($conn, (int)$a['owner_analyst_id']);
        return StartersService::openFromSubmission($conn, $a, $payload, self::companyGuardOn($conn) ? self::$ctxWorkflowTenant : null);
    }

    private static function action_create_project(array $args, array $payload): array
    {
        $a = [];
        foreach (['name', 'summary', 'business_case', 'estimated_cost', 'estimated_benefit', 'target_end_date'] as $k) $a[$k] = self::argString($args, $k, $payload);
        foreach (['methodology', 'priority'] as $k) $a[$k] = (string)($args[$k] ?? '');
        $a['owner_analyst_id'] = self::argInt($args, 'owner_analyst_id', $payload);
        require_once __DIR__ . '/../../includes/projects/intake.php';
        $conn = connectToDatabase();
        if (!empty($a['owner_analyst_id'])) self::assertAnalystReachesRunCompany($conn, (int)$a['owner_analyst_id']);
        // GH #209: a company's own workflow proposes the project in that company.
        return projectCreateFromAction($conn, $a, $payload, self::companyGuardOn($conn) ? self::$ctxWorkflowTenant : null);
    }

    /**
     * create_ticket: raises a new ticket.
     *
     * When the event carries a form submission the job goes to the shared
     * form-to-ticket path (catalogueRaiseTicketFromSubmissionId), with the
     * configured args as overrides. Otherwise it finds or creates the requester
     * by email, numbers the ticket with TicketNumbering, applies the
     * confidential defaults and adds the opening message and a "Ticket Created"
     * audit row, all in one transaction.
     *
     * @param array $args  the action's args: subject, body, priority_id, department_id, type_id, assigned_team_id,
     *     assigned_analyst_id, from_email, from_name
     * @param array $payload  the run's payload; a submission.id sends the job down the form-to-ticket path
     * @writes tickets, emails, ticket_audit, users - a requester row for a new email address
     */
    /**
     * "Create a ticket" - and, when its tick says so, link the new ticket as a CHILD of the
     * ticket that ran the workflow (discussion #304). The link is the ordinary ticket-to-ticket
     * link (includes/ticket_links.php, the same as Link ticket on a ticket), so it shows in both
     * tickets' Linked tickets with nothing new to learn. A run with no ticket behind it (a form
     * submission, a project) has nothing to be a child of: the ticket is raised and the result
     * says why it was not linked. A link that fails fails the run, with the reason - never silent.
     *
     * @param array $args  the action's saved args (create_ticket's, plus as_child)
     * @param array $payload  the run's payload; ticket.id is the ticket that ran the workflow
     */
    private static function action_create_ticket(array $args, array $payload): array
    {
        $result = self::createTicketForRun($args, $payload);
        if (!self::argBool($args, 'as_child', $payload, false)) return $result;
        $parentId = (int)(self::dotGet($payload, 'ticket.id') ?? ($payload['ticket_id'] ?? 0));
        $childId  = (int)($result['ticket_id'] ?? 0);
        if ($parentId <= 0) return $result + ['child_of' => null, 'child_of_note' => 'No ticket ran this workflow, so the new ticket has no parent.'];
        if ($childId <= 0 || $childId === $parentId) return $result;
        require_once dirname(__DIR__, 2) . '/includes/ticket_links.php';
        $conn = connectToDatabase();
        // As the system: a workflow has no analyst whose access to check. Every other rule of a
        // link stands - same company, one parent, no loops (ticketLinkCreate()).
        $link = ticketLinkCreate($conn, 0, $childId, $parentId, 'child_of', true);
        if (empty($link['success'])) {
            throw new Exception('Ticket ' . ($result['ticket_number'] ?? $childId) . ' was raised, but it could not be linked as a child: ' . ($link['error'] ?? 'unknown reason'));
        }
        return $result + ['child_of' => $parentId];
    }

    /**
     * #624: the priority a form's answer gives - "Priority from the answer to <question>", with
     * each of that question's answers mapped to a priority (args priority_question, priority_map).
     * Null when nothing is set up, the answer is blank, or the answer is not mapped: the caller
     * then keeps the step's fixed Priority, or the default. The answer is read from
     * submission.fields, the map keyed by question label the payload already carries. The
     * priority is still checked for the ticket's company when the ticket is raised
     * (ticketPriorityForNewTicket()), so a mapping to a priority that company does not use falls
     * back to its default rather than failing the request.
     *
     * @param array $args  the step's args
     * @param array $payload  the run's payload (a form submission's)
     */
    private static function priorityFromAnswer(array $args, array $payload): ?int
    {
        $question = trim((string)($args['priority_question'] ?? ''));
        $map = $args['priority_map'] ?? null;
        if ($question === '' || !is_array($map)) return null;
        $fields = self::dotGet($payload, 'submission.fields');
        $answer = is_array($fields) ? trim((string)($fields[$question] ?? '')) : '';
        if ($answer === '' || empty($map[$answer])) return null;
        $id = (int)$map[$answer];
        if ($id <= 0) return null;
        // TRAP: a mapping outlives the priority it names - one deleted or no longer in use since the
        // form was set up. Unchecked it reached the ticket INSERT and failed the request on an install
        // without per-company priorities (ticketPriorityForNewTicket() only checks per company), so a
        // stale mapping would stop every ticket from that form. Now it falls back like an unmapped answer.
        $ok = connectToDatabase()->prepare("SELECT 1 FROM ticket_priorities WHERE id = ? AND is_active = 1");
        $ok->execute([$id]);
        return $ok->fetchColumn() ? $id : null;
    }

    /** "Create a ticket" itself - the ticket, before any child link (action_create_ticket()). */
    private static function createTicketForRun(array $args, array $payload): array
    {
        $subject            = self::argString($args, 'subject', $payload);
        $body               = self::argString($args, 'body',    $payload);
        $priorityId         = self::argInt($args, 'priority_id',         $payload);
        $departmentId       = self::argInt($args, 'department_id',       $payload);
        $typeId             = self::argInt($args, 'type_id',             $payload);
        $assignedTeamId     = self::argInt($args, 'assigned_team_id',    $payload);
        $assignedAnalystId  = self::argInt($args, 'assigned_analyst_id', $payload);
        $mailboxId          = self::argInt($args, 'mailbox_id',          $payload);
        $fromEmail          = self::argString($args, 'from_email', $payload);
        $fromName           = self::argString($args, 'from_name',  $payload);
        // GH #420: the question whose picked person is the requester. Only a person
        // lookup counts - a picked laptop is nobody to raise a ticket for.
        $requesterQuestion  = trim((string)($args['requester_question'] ?? ''));
        $requesterUserId    = 0;
        if ($requesterQuestion !== '') {
            $picked = self::dotGet($payload, 'submission.lookups') ?? [];
            $picked = is_array($picked) ? ($picked[$requesterQuestion] ?? null) : null;
            if (!is_array($picked) || ($picked['source'] ?? '') !== 'user' || empty($picked['id'])) {
                throw new Exception('No person was picked in "' . $requesterQuestion . '", so there is no requester to raise the ticket for');
            }
            $requesterUserId = (int)$picked['id'];
        }

        // When the event that fired this carries a form submission, hand the whole
        // job to the shared form-to-ticket path instead of building a second,
        // weaker ticket here. That path resolves the requester by users.id rather
        // than by matching an email string, sets the company from their own
        // record, and renders the answers as a fully-escaped table — none of which
        // this handler ever did. The configured args become overrides on top, so
        // an author who set a priority or a queue still gets exactly that.
        //
        // Everything else — a fan-out from ticket.created, say — keeps the
        // original behaviour below, unchanged.
        $submissionId = (int)(self::dotGet($payload, 'submission.id') ?? 0);
        if ($submissionId > 0) {
            require_once __DIR__ . '/../../includes/catalogue_approvals.php';
            $conn = connectToDatabase();
            $priorityId = self::priorityFromAnswer($args, $payload) ?? $priorityId;   // #624
            self::assertRecordInRunCompany($conn, 'form_submissions', $submissionId, 'form submission');
            if ($assignedAnalystId) self::assertAnalystReachesRunCompany($conn, $assignedAnalystId);
            $mailboxId = self::mailboxForNewTicket($conn, $mailboxId, $payload);
            // TRAP: a second "Create a ticket" in the SAME run must raise a new ticket.
            //   catalogueRaiseTicketFromSubmissionId() hands back the submission's
            //   ticket once it has one - right across runs (a rule on .approved after
            //   the approval raised it), wrong within one: the shipped "New starter
            //   onboarding fan-out" raised IT and then got IT back for HR and
            //   Facilities. An earlier step of this run raised it => a fresh one.
            $raisedThisRun = [];
            foreach ((array)($payload['steps'] ?? []) as $st) {
                if (is_array($st) && !empty($st['ticket_id'])) $raisedThisRun[(int)$st['ticket_id']] = true;
            }
            $subTicket = (int)($conn->query("SELECT ticket_id FROM form_submissions WHERE id = " . (int)$submissionId)->fetchColumn() ?: 0);
            return catalogueRaiseTicketFromSubmissionId($conn, $submissionId, [
                '_new_ticket'         => $subTicket > 0 && isset($raisedThisRun[$subTicket]),
                // Blank means "not configured", so it must not reach the shared
                // path as an override — that is what lets the submission supply
                // the sensible default instead.
                'subject'             => $subject !== '' ? $subject : null,
                'body_html'           => $body !== '' ? nl2br(htmlspecialchars($body)) : null,
                'priority_id'         => $priorityId,
                'department_id'       => $departmentId,
                'ticket_type_id'      => $typeId,
                'assigned_team_id'    => $assignedTeamId,
                'assigned_analyst_id' => $assignedAnalystId,
                'mailbox_id'          => $mailboxId,
                'from_email'          => $fromEmail,
                'from_name'           => $fromName,
                'requester_user_id'   => $requesterUserId ?: null,   // GH #420
                'audit_note'          => 'Raised from a form submission by a workflow',
                '_channel'            => 'workflow',   // GH #230: for the type rules
            ]);
        }

        if ($subject === '') throw new Exception('subject is required');

        $conn = connectToDatabase();
        if ($assignedAnalystId) self::assertAnalystReachesRunCompany($conn, $assignedAnalystId);
        $mailboxId = self::mailboxForNewTicket($conn, $mailboxId, $payload);
        $conn->beginTransaction();
        try {
            // Resolve / upsert the user row by email so the ticket has a
            // requester. If from_email is blank we leave user_id null —
            // the rest of the app handles unattributed tickets fine.
            require_once dirname(__DIR__, 2) . '/includes/tenancy.php';
            $userId = null;
            $userTenant = null;
            if ($fromEmail !== '') {
                // GH #308: the person whose main or linked address it is.
                require_once dirname(__DIR__, 2) . '/includes/user_emails.php';
                $uLookup = $conn->prepare('SELECT id, tenant_id FROM users WHERE id = ? LIMIT 1');
                $uLookup->execute([(int)(userIdForEmail($conn, $fromEmail) ?? 0)]);
                $found = $uLookup->fetch(PDO::FETCH_ASSOC);
                if ($found && self::companyGuardOn($conn)) {
                    // GH #209: a company's workflow raises tickets for its own people.
                    $ft = $found['tenant_id'] !== null ? (int)$found['tenant_id'] : null;
                    if ($ft !== null && $ft !== self::$ctxWorkflowTenant) {
                        throw new Exception(self::otherCompanyMessage($conn, "The requester {$fromEmail}"));
                    }
                }
                if (!$found) {
                    // A new requester gets the company their domain maps to, as on
                    // every other path that creates one (null = triage) - or, from a
                    // company's own workflow (GH #209), that company.
                    $userTenant = self::companyGuardOn($conn) ? self::$ctxWorkflowTenant : resolveTenantForNewUser($conn, $fromEmail);
                    $conn->prepare('INSERT INTO users (email, display_name, tenant_id, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
                         ->execute([$fromEmail, $fromName !== '' ? $fromName : $fromEmail, $userTenant]);
                    $userId = (int)$conn->lastInsertId();
                } else {
                    $userId = (int)$found['id'];
                    $userTenant = $found['tenant_id'] !== null ? (int)$found['tenant_id'] : null;
                }
            }

            // 🔴 The ticket's company. This INSERT used to store none, so every
            // workflow-raised ticket landed in triage on a multi-company install,
            // whatever ticket or person the rule fired for. Reported privately,
            // October 2026. The same order as the form-submission branch above:
            // the ticket that fired the rule, then the requester, then triage
            // (multi-company) or the Default company (single-company).
            $ticketTenant = null;
            $firedFor = (int)(self::dotGet($payload, 'ticket.id') ?? 0);
            if ($firedFor > 0) {
                $tt = $conn->prepare('SELECT tenant_id FROM tickets WHERE id = ?');
                $tt->execute([$firedFor]);
                $v = $tt->fetchColumn();
                $ticketTenant = ($v !== false && $v !== null) ? (int)$v : null;
            }
            if ($ticketTenant === null) $ticketTenant = $userTenant;
            // GH #209: a company's own workflow always raises in its own company.
            if (self::companyGuardOn($conn)) $ticketTenant = self::$ctxWorkflowTenant;
            if ($ticketTenant === null && !isMultiTenant($conn)) $ticketTenant = getDefaultTenantId($conn);

            // Default status = the CONFIGURED default, not the literal name 'Open',
            // which an admin may rename or translate (#79).
            $statusId = $conn->query("SELECT id FROM ticket_statuses WHERE is_active = 1 ORDER BY is_default DESC, display_order, id LIMIT 1")->fetchColumn();
            $statusId = $statusId ? (int)$statusId : null;

            // A step that names a priority gets it when the ticket's company can use it, else that company's default.
            // A step that names none creates the ticket with no priority.
            if ($priorityId) {
                require_once dirname(__DIR__, 2) . '/includes/ticket_priorities.php';
                $priorityId = ticketPriorityForNewTicket($conn, $ticketTenant !== null ? (int)$ticketTenant : null, (int)$priorityId);
            }

            // TRAP: the install's numbering, never a number made here - see
            //   messagingGenerateTicketNumber() for what went wrong when it was.
            // GH #230: the step names no type, so the type rules / default may -
            // before the number, which can carry it.
            // GH #218: the step names no department, so the company's default -
            // before the type rules, which can match on the department.
            require_once dirname(__DIR__, 2) . '/includes/tenant_settings.php';
            [$departmentId, $departmentNote] = ticketDepartmentForNewTicket($conn, $ticketTenant !== null ? (int)$ticketTenant : null, $departmentId ?: null);
            $typePick = null;
            if (!$typeId) {
                require_once dirname(__DIR__, 2) . '/includes/ticket_type_rules.php';
                $typePick = ticketTypeAutoPick($conn, $ticketTenant, [
                    'channel' => 'workflow', 'mailbox_id' => $mailboxId, 'department_id' => $departmentId ?: null,
                    'subject' => $subject, 'requester_email' => $fromEmail,
                ]);
                $typeId = $typePick['type_id'] ?? null;
            }
            require_once dirname(__DIR__, 2) . '/includes/ticket_numbering.php';
            $ticketNumber = TicketNumbering::next($conn, $typeId ? (int)$typeId : null, $ticketTenant);

            // owner_id with assigned_analyst_id, as every other path that creates
            // or assigns a ticket sets both: the Owner field reads owner_id, so the
            // ticket showed "Unassigned" (GH #216).
            $conn->prepare(
                "INSERT INTO tickets (ticket_number, subject, status_id, priority_id,
                                     department_id, ticket_type_id, assigned_team_id,
                                     assigned_analyst_id, owner_id,
                                     user_id, tenant_id, created_datetime, updated_datetime)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            )->execute([
                $ticketNumber, $subject, $statusId, $priorityId,
                $departmentId, $typeId, $assignedTeamId, $assignedAnalystId, $assignedAnalystId, $userId, $ticketTenant,
            ]);
            $newTicketId = (int)$conn->lastInsertId();
            // GH #311: the requester's location, if Tickets -> Settings says so.
            require_once __DIR__ . '/../../includes/record_locations.php';
            ticketApplyRequesterLocation($conn, (int)$newTicketId);
            ticketDepartmentNote($conn, $newTicketId, $departmentNote);
            if ($typePick) ticketTypeAutoRecord($conn, $newTicketId, $typePick);
            // Confidential defaults (discussion #62) - the rule may have put it in a
            // confidential department. Every ticket-creating path calls this.
            require_once dirname(__DIR__, 2) . '/includes/ticket_sensitivity.php';
            ticketSensitivityApplyDefaults($conn, $newTicketId);

            // Initial "Manual" email entry so the new ticket appears in the
            // inbox like all others (same trick api/tickets/create_ticket.php
            // uses). If body is blank we still want a row.
            $safeBody = $body !== '' ? $body : '(created by workflow)';
            $bodyHtml = nl2br(htmlspecialchars($safeBody));
            $bodyPreview = substr(strip_tags($safeBody), 0, 200);
            $conn->prepare(
                "INSERT INTO emails (subject, from_address, from_name, to_recipients,
                                    received_datetime, body_preview, body_content, body_type,
                                    has_attachments, importance, is_read, ticket_id,
                                    is_initial, direction, mailbox_id)
                 VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?, 'html', 0, 'normal', 1, ?, 1, 'Manual', ?)"
            )->execute([
                $subject,
                $fromEmail !== '' ? $fromEmail : '',
                $fromName  !== '' ? $fromName  : ($fromEmail ?: 'Workflow Engine'),
                $fromEmail !== '' ? $fromEmail : '',
                $bodyPreview, $bodyHtml, $newTicketId, $mailboxId,
            ]);

            $conn->prepare(
                "INSERT INTO ticket_audit (ticket_id, analyst_id, field_name, old_value, new_value, created_datetime)
                 VALUES (?, NULL, 'Ticket Created', NULL, 'Created by workflow', UTC_TIMESTAMP())"
            )->execute([$newTicketId]);

            $conn->commit();
            return [
                'ticket_id'     => $newTicketId,
                'ticket_number' => $ticketNumber,
                'subject'       => $subject,
            ];
        } catch (Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    /**
     * The mailbox a workflow-raised ticket belongs to: the one the rule chose,
     * else the mailbox of the ticket that fired the rule, else none.
     *
     * A ticket's mailbox is the one on its opening message (emails.mailbox_id),
     * and every send - a Reply, a "Send an email" step - looks there. A ticket
     * raised with none can never be emailed, which is what GH #216 ran into.
     * Inheriting the firing ticket's mailbox keeps a fan-out ("new starter" ->
     * an IT ticket) replying from the address the requester already wrote to.
     *
     * @param int|null $mailboxId  the action's mailbox_id arg, if set
     * @param array $payload  the run's payload; ticket.id is the ticket that fired the rule
     */
    private static function mailboxForNewTicket(PDO $conn, ?int $mailboxId, array $payload): ?int
    {
        if ($mailboxId) {
            self::assertSharedOrRunCompany($conn, 'target_mailboxes', $mailboxId, 'mailbox');
            return $mailboxId;
        }
        $firedFor = (int)(self::dotGet($payload, 'ticket.id') ?? 0);
        if ($firedFor <= 0) return null;
        $stmt = $conn->prepare(
            'SELECT mailbox_id FROM emails WHERE ticket_id = ? AND mailbox_id IS NOT NULL
              ORDER BY is_initial DESC, received_datetime ASC LIMIT 1'
        );
        $stmt->execute([$firedFor]);
        $v = $stmt->fetchColumn();
        return $v !== false ? (int)$v : null;
    }

    /**
     * POST a payload to an external URL — the outbound-webhook action.
     *
     * Two modes, chosen by the `preset` arg:
     *   - a chat preset (slack / teams / discord) wraps the rendered `message`
     *     in that platform's expected JSON shape, so the common case is
     *     one field to fill;
     *   - `custom` sends the rendered `body` verbatim (must be valid JSON), so
     *     any target's exact payload can be produced with {{template}} vars.
     *
     * If a signing `secret` is set, the raw body is HMAC-SHA256 signed and the
     * hex digest sent as X-FreeITSM-Signature so the receiver can verify the
     * call really came from this install. The step only queues the delivery
     * (webhookEnqueue); the worker in cron/webhook_deliveries.php sends it, with
     * the tries, timeout and interrupted-send handling set on System > Webhooks,
     * so a slow or dead URL never holds up the host request.
     *
     * @param array $args  the action's args: preset, url and secret (stored encrypted), message, body
     * @param array $payload  the run's payload; cut down first for a confidential ticket
     */
    private static function action_send_webhook(array $args, array $payload): array
    {
        require_once dirname(__DIR__, 2) . '/includes/webhook_delivery.php';
        $conn = connectToDatabase();

        // The URL and signing secret are stored ENCRYPTED in workflows.actions.
        // Decrypt them here, at the point of use — otherwise we'd sign with the
        // ciphertext and POST to a URL that is a base64 blob. Values written
        // before encryption was introduced pass through untouched.
        foreach (['url', 'secret'] as $k) {
            if (isset($args[$k]) && $args[$k] !== '') {
                $args[$k] = webhookDecrypt((string)$args[$k]);
            }
        }

        // If the body embeds a full object ({{ticket.full}}) or the Full record
        // format is chosen, load + serialise the record (reusing the REST API
        // serialisers) so the same rich, typed shape the API returns is sent.
        // Only when needed — a plain Slack ping shouldn't trigger an extra query.
        // A confidential ticket leaves as its number and status only - never its
        // subject, text or requester (discussion #62). Done BEFORE the full-record
        // enrichment, which is then skipped: the full record IS the content.
        require_once dirname(__DIR__, 2) . '/includes/ticket_sensitivity.php';
        $redacted = ticketRedactForOutbound($conn, $payload);
        $isConfidential = !empty($redacted['confidential']);
        $payload = $redacted;

        $preset = strtolower(trim((string)($args['preset'] ?? '')));
        if (!$isConfidential && ($preset === 'full' || str_contains((string)($args['body'] ?? ''), '.full'))) {
            $payload = self::enrichWithFullObjects($conn, $payload);
        }

        $req = self::buildWebhookRequest($args, $payload);

        $deliveryId = webhookEnqueue($conn, [
            'workflow_id'  => self::$ctxWorkflowId,
            'execution_id' => self::$ctxExecutionId,
            'preset'       => $req['preset'],
            'url'          => $req['url'],
            'method'       => 'POST',
            'headers'      => $req['headers'],
            'body'         => $req['body'],
        ]);
        // Never log the secret or the full body; enough to audit the queueing.
        return [
            'queued'      => true,
            'delivery_id' => $deliveryId,
            'preset'      => $req['preset'],
            'url'         => preg_replace('#(https?://[^/]+).*#i', '$1/…', $req['url']),
            'signed'      => $req['signed'],
            'bytes'       => strlen($req['body']),
        ];
    }

    // -----------------------------------------------------------------
    //  External issue trackers (#949)
    // -----------------------------------------------------------------

    /**
     * Raise an issue in an external tracker from this ticket.
     *
     * ⚠️ Everything that decides whether this is SAFE lives in
     * integrationsEscalate(), not here — most importantly the company guard that
     * refuses to escalate one client's ticket into another client's tracker.
     * This handler deliberately does no checking of its own: a second copy of
     * that logic is a second copy to get wrong, and a workflow's args are
     * editable by anyone who can author workflows.
     *
     * Dry run never reaches this method — runInner() short-circuits before
     * executeAction(), so a workflow test cannot mint a real issue.
     *
     * @param array $args  the action's args: ticket_id, connection_id, project, issue_type, summary, body, skip_if_linked
     * @param array $payload  the run's payload, for the {{merge codes}} and the default description
     */
    private static function action_escalate_to_tracker(array $args, array $payload): array
    {
        $ticketId     = self::argInt($args, 'ticket_id', $payload);
        $connectionId = self::argInt($args, 'connection_id', $payload);
        $project      = self::argString($args, 'project',    $payload);
        $issueType    = self::argString($args, 'issue_type', $payload);
        $summary      = self::argString($args, 'summary',    $payload);
        $bodyText     = self::argString($args, 'body',       $payload);

        if (!$ticketId)     throw new Exception('ticket_id is required');
        if (!$connectionId) throw new Exception('a tracker connection is required');
        // A confidential ticket is never copied into an external tracker by a
        // workflow: nobody is there to see the warning an analyst gets and decide
        // (discussion #62). Skipped, not failed, so the rest of the workflow runs
        // and the run history says why.
        require_once dirname(__DIR__, 2) . '/includes/ticket_sensitivity.php';
        if (ticketIsConfidential(connectToDatabase(), $ticketId)) {
            return ['skipped' => true, 'reason' => 'confidential', 'ticket_id' => $ticketId];
        }
        // ⚠️ No check on $project here any more. A blank one means "use the
        // connection's mapping", and only the service knows what that resolves
        // to. If nothing resolves, integrationsEscalate() still refuses — with a
        // better message than this could give, because by then it knows whether
        // the install has any mapping at all.

        require_once __DIR__ . '/../../includes/integrations/integrations.php';
        $conn = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');

        // The description: what the admin typed, or a sensible default built from
        // the ticket. Either way it becomes an IssueDoc, so the connector decides
        // the format (ADF for Jira Cloud, wiki markup for Data Center) and this
        // code never has to know which.
        $doc = new IssueDoc();
        if ($bodyText !== '') {
            $doc->para($bodyText);
        } else {
            $doc->heading('Raised in FreeITSM');
            $ref = (string)($payload['ticket']['ticket_number'] ?? $payload['ticket']['id'] ?? $ticketId);
            // A LINK, not just the reference. This is the unattended path — a rule
            // raising the issue at 3am — so it is the one a developer is most
            // likely to be reading with no idea where the ticket lives. Absolute,
            // because it is read inside the tracker; see integrationsAbsoluteUrl().
            $doc->para('Ticket ', IssueDoc::link(
                integrationsAbsoluteUrl($conn, 'tickets/?id=' . (int)$ticketId), $ref));
            $requester = (string)($payload['ticket']['requester_email'] ?? '');
            if ($requester !== '') $doc->para('Reported by: ' . $requester);
            $doc->rule();
            // ⚠️ Public request text only. ticket_notes.is_internal exists for a
            // reason and an internal note must never cross into a system the
            // whole dev org can read.
            $desc = (string)($payload['ticket']['description'] ?? $payload['ticket']['subject'] ?? '');
            if ($desc !== '') $doc->para($desc);
        }

        $result = integrationsEscalate($conn, [
            'entity_type'    => 'ticket',
            'entity_id'      => $ticketId,
            'connection_id'  => $connectionId,
            'target'         => ['project' => $project, 'issue_type' => $issueType ?: 'Bug'],
            'summary'        => $summary,
            'body'           => $doc,
            'skip_if_linked' => self::argBool($args, 'skip_if_linked', $payload, true),
            'analyst_id'     => null,   // unattended: the workflow is the actor
        ]);

        if (!empty($result['skipped'])) {
            return ['skipped' => true, 'reason' => $result['reason'] ?? 'already_linked', 'ticket_id' => $ticketId];
        }
        return [
            'ticket_id'    => $ticketId,
            'external_key' => $result['external_key'] ?? null,
            'external_url' => $result['external_url'] ?? null,
            'status'       => $result['status_category'] ?? null,
        ];
    }

    /**
     * Post a comment onto the issue this ticket is already linked to.
     *
     * Does nothing (rather than failing) when there is no link: a rule like "when
     * the status changes, tell the dev team" will fire on plenty of tickets that
     * were never escalated, and that is not an error.
     *
     * @param array $args  the action's args: ticket_id, note
     * @param array $payload  the run's payload, for the {{merge codes}}
     */
    private static function action_send_note_to_tracker(array $args, array $payload): array
    {
        $ticketId = self::argInt($args, 'ticket_id', $payload);
        $note     = self::argString($args, 'note', $payload);
        if (!$ticketId)  throw new Exception('ticket_id is required');
        if ($note === '') throw new Exception('note is required');
        // A confidential ticket is never copied into an external tracker by a
        // workflow: nobody is there to see the warning an analyst gets and decide
        // (discussion #62). Skipped, not failed, so the rest of the workflow runs
        // and the run history says why.
        require_once dirname(__DIR__, 2) . '/includes/ticket_sensitivity.php';
        if (ticketIsConfidential(connectToDatabase(), $ticketId)) {
            return ['skipped' => true, 'reason' => 'confidential', 'ticket_id' => $ticketId];
        }

        require_once __DIR__ . '/../../includes/integrations/integrations.php';
        $conn  = connectToDatabase();
        self::assertRecordInRunCompany($conn, 'tickets', $ticketId, 'ticket');
        $links = integrationsLinksFor($conn, 'ticket', $ticketId);
        if (!$links) {
            return ['skipped' => true, 'reason' => 'no_linked_issue', 'ticket_id' => $ticketId];
        }

        $posted = [];
        foreach ($links as $link) {
            $connection = integrationsLoadConnection($conn, (int)$link['connection_id']);
            if (!$connection || empty($connection['is_active'])) continue;
            try {
                $provider  = integrationsProviderFor($connection);
                $commentId = $provider->addComment((string)$link['external_id'], (new IssueDoc)->para($note));
                // Echo suppression, guard 1: remember what we wrote, so the poll
                // recognises it coming back instead of importing our own comment
                // as a note and pushing it again.
                integrationsRecordOutboundComment($conn, (int)$link['id'], $commentId);
                $posted[]  = ['key' => $link['external_key'], 'comment_id' => $commentId];
            } catch (Exception $e) {
                // One unreachable tracker must not lose the others, and must not
                // fail the whole workflow run.
                error_log('send_note_to_tracker: ' . $e->getMessage());
            }
        }
        return ['ticket_id' => $ticketId, 'posted' => $posted, 'count' => count($posted)];
    }

    /**
     * Build the outbound-webhook HTTP request (url, headers incl. any HMAC
     * signature, and the rendered/validated JSON body) from the action's args
     * and the trigger payload. Shared by the live action (action_send_webhook,
     * which then enqueues the result) and the editor's "Send test" preview
     * endpoint (which sends it synchronously) — so the test can never drift
     * from a real send. Throws on any validation failure (bad url, empty
     * message, invalid JSON).
     *
     * The optional HMAC-SHA256 signature is computed here so the secret itself
     * is never stored — only the resulting X-FreeITSM-Signature header travels
     * on (retries reuse it: same body → same signature).
     *
     * @param array $args  the send_webhook args with url and secret already decrypted: preset, url, secret, message, body
     * @param array $payload  the run's payload (with <key>.full for the Full record format)
     * @return array{preset:string,url:string,body:string,headers:array<int,string>,signed:bool}
     */
    public static function buildWebhookRequest(array $args, array $payload): array
    {
        $preset = strtolower(trim((string)($args['preset'] ?? 'custom'))) ?: 'custom';
        $url    = self::argString($args, 'url', $payload);
        if ($url === '') throw new Exception('url is required');
        if (!preg_match('#^https?://#i', $url)) throw new Exception('url must be an http(s) URL');

        // Build the request body for the chosen format.
        if ($preset === 'full') {
            // Send the entire record — exactly the shape the REST API returns for
            // GET /<resource>/{id}. The full object is attached to the payload by
            // enrichWithFullObjects() (under <key>.full) before we get here.
            $full = null;
            foreach ($payload as $v) {
                if (is_array($v) && isset($v['full']) && is_array($v['full'])) { $full = $v['full']; break; }
            }
            if ($full === null) {
                throw new Exception('the full-record format needs a trigger that carries a record with a full object (ticket, change, problem, task, asset, knowledge, contract, supplier, calendar event, software licence, service-status incident, form submission or catalogue request events)');
            }
            $bodyJson = json_encode($full, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } elseif (isset(self::webhookFormats()[$preset])) {
            // A message-wrapping format — Slack, Teams, Discord, or anything the
            // admin has added under Workflows → Settings → Message formats.
            $fmt     = self::webhookFormats()[$preset];
            $message = self::argString($args, 'message', $payload);
            if ($message === '') throw new Exception('message is required for the ' . $preset . ' format');
            $bodyJson = self::renderFormatBody($fmt['body_template'], $message, $payload);
        } elseif ($preset !== 'custom') {
            // A workflow referencing a format that has since been deleted or
            // deactivated. Fail loudly — silently falling back to some other
            // shape would post a malformed payload the receiver would reject
            // for no visible reason.
            throw new Exception(
                'unknown message format "' . $preset . '" — it may have been deleted under '
                . 'Workflows → Settings → Message formats. Pick a format that still exists.'
            );
        } else {
            // Custom: render the raw JSON body and validate it parses.
            $bodyJson = self::argString($args, 'body', $payload);
            if ($bodyJson === '') throw new Exception('a JSON body is required for the custom format');
            if (json_decode($bodyJson) === null && strtolower(trim($bodyJson)) !== 'null') {
                throw new Exception('the rendered body is not valid JSON: ' . json_last_error_msg());
            }
        }

        $headers = ['Content-Type: application/json', 'User-Agent: FreeITSM-Webhook/1'];
        $secret = trim((string)($args['secret'] ?? ''));
        if ($secret !== '') {
            $headers[] = 'X-FreeITSM-Signature: sha256=' . hash_hmac('sha256', $bodyJson, $secret);
        }

        return ['preset' => $preset, 'url' => $url, 'body' => $bodyJson, 'headers' => $headers, 'signed' => $secret !== ''];
    }

    /**
     * Enrich a trigger payload with the FULL, API-shaped version of its primary
     * object, reusing the REST API serialisers so a webhook can emit exactly the
     * JSON that GET /<resource>/{id} returns — rich, consistent and already typed
     * in the OpenAPI spec. The full object is attached under <key>.full, so a
     * Custom body can embed the whole record with {{ticket.full}} (the template
     * engine json_encodes arrays), and the "Full record" preset sends it wholesale.
     *
     * Extend $registry to cover more trigger object types — one entry per resource
     * is the single, typed source of truth for its shape. Best-effort: a load
     * failure is swallowed so the webhook still sends (just without .full).
     *
     * @param array $payload  the event payload; each object fullObjectLoaders() knows gains a .full
     */
    public static function enrichWithFullObjects(PDO $conn, array $payload): array
    {
        // key = the payload key an event ships (e.g. 'change' for change.*); the
        // loader reproduces exactly what GET /<resource>/{id} returns by reusing
        // the REST API's own SELECT + serialiser, so `.full` is byte-for-byte the
        // API shape. We run the RAW select (not the apiLoadX() helpers) on purpose:
        // those call apiError()/exit on a missing or out-of-scope row, which would
        // abort the host module's request. Best-effort throughout — any failure is
        // swallowed so the webhook still sends (just without `.full`).
        //
        // Deferred on purpose: `cmdb.object.*` and `network_diagram.*`. Their API
        // GET hydrates deep child collections (typed properties / nodes+connectors)
        // beyond a single select+serialise; those events still carry id+name inline.
        foreach (self::fullObjectLoaders($conn) as $key => $loader) {
            if (empty($payload[$key]['id']) || isset($payload[$key]['full'])) continue;
            try {
                $full = $loader((int)$payload[$key]['id']);
                if ($full) $payload[$key]['full'] = $full;
            } catch (Throwable) { /* full object is best-effort */ }
        }
        return $payload;
    }

    /**
     * The registry of full-object loaders, keyed by payload key. Each loader takes
     * an id and returns the API-shaped record (or null if gone). Built per-call (not
     * a static, so it can hold closures) — cheap, since it only runs when a webhook
     * actually needs a full object. One entry per resource whose GET /{id} is a
     * clean select+serialise; add a resource here to light up its `.full`.
     */
    private static function fullObjectLoaders(PDO $conn): array
    {
        $R = dirname(__DIR__, 2);
        $one = function (string $resourceFile, string $selectFn, string $where, callable $serialize) use ($conn, $R) {
            return function (int $id) use ($conn, $R, $resourceFile, $selectFn, $where, $serialize) {
                require_once $R . '/api/v1/lib/response.php';
                require_once $R . '/api/v1/resources/' . $resourceFile;
                $stmt = $conn->prepare($selectFn($conn) . $where);   // extra arg ignored by selects that take none
                $stmt->execute([$id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                return $row ? $serialize($conn, $row) : null;
            };
        };
        return [
            // GH #328: with `related` (counts and links), as GET /tickets/{id} has it
            'ticket'           => $one('tickets.php',        'apiTicketSelect',         ' WHERE t.id = ? LIMIT 1',  fn($c, $r) => apiSerializeTicket($r) + ['related' => apiTicketRelated($c, (int)$r['id'], null)]),
            'change'           => $one('changes.php',        'apiChangeSelect',         ' WHERE c.id = ? LIMIT 1',  fn($c, $r) => apiSerializeChange($r)),
            'problem'          => $one('problems.php',        'apiProblemSelect',        ' WHERE p.id = ? LIMIT 1',  fn($c, $r) => apiSerializeProblem($r)),
            // GH #328: with `related` (counts and links), as GET /tasks/{id} has it
            'task'             => $one('tasks.php',          'apiTaskSelect',           ' WHERE t.id = ? LIMIT 1',  fn($c, $r) => apiSerializeTask($c, $r) + ['related' => apiTaskRelated($c, (int)$r['id'], null)]),
            'asset'            => $one('assets.php',          'apiAssetSelect',          ' WHERE a.id = ? LIMIT 1',  fn($c, $r) => apiSerializeAsset($c, $r)),
            'article'          => $one('knowledge.php',       'apiKnowledgeSelect',      ' WHERE a.id = ? LIMIT 1',  fn($c, $r) => apiSerializeArticle($c, $r, true)),
            'contract'         => $one('contracts.php',       'apiContractSelect',       ' WHERE c.id = ? LIMIT 1',  fn($c, $r) => apiSerializeContract($r)),
            'supplier'         => $one('contracts.php',       'apiSupplierSelect',       ' WHERE s.id = ? LIMIT 1',  fn($c, $r) => apiSerializeSupplier($r)),
            'calendar_event'   => $one('calendar.php',        'apiCalendarEventSelect',  ' WHERE e.id = ? LIMIT 1',  fn($c, $r) => apiSerializeCalendarEvent($r)),
            'software_licence' => $one('software.php',        'apiSoftwareLicenceSelect', ' WHERE l.id = ? LIMIT 1', fn($c, $r) => apiSerializeLicence($r)),
            'incident'         => $one('service_status.php',  'apiServiceIncidentSelect', ' WHERE si.id = ? LIMIT 1', fn($c, $r) => apiSerializeIncident($c, $r)),
            // GH #326/#327: a form submission, exactly as GET /forms/{id}/submissions/{id} returns it -
            // every answer beside its field, checkboxes as lists, a table as rows with its columns.
            // form.submitted and the three catalogue_request.* events all carry `submission`. Until
            // 5.2.0 it was missing here, so Full record failed on every form event - in a workflow
            // with this error, and in a form's own What happens next with nothing to show for it.
            'submission'       => $one('forms.php',           'apiFormSubmissionsSelect', ' WHERE s.id = ? LIMIT 1', fn($c, $r) => apiSerializeFormSubmission($c, $r)),
        ];
    }

    // -----------------------------------------------------------------
    //  Helpers
    // -----------------------------------------------------------------

    /**
     * Dotted-path getter — `dotGet(['ticket' => ['id' => 5]], 'ticket.id')` → 5.
     *
     * @param array $haystack  the array to read
     * @param string $path  the dotted path, e.g. 'ticket.id'; '' or a missing level gives null
     */
    private static function dotGet(array $haystack, string $path)
    {
        if ($path === '') return null;
        $parts = explode('.', $path);
        $cur = $haystack;
        foreach ($parts as $p) {
            if (is_array($cur) && array_key_exists($p, $cur)) {
                $cur = $cur[$p];
            } else {
                return null;
            }
        }
        return $cur;
    }

    /**
     * A JSON column (a workflow's conditions or actions) decoded to an array; [] when empty or not valid JSON.
     *
     * @param mixed $raw  the stored JSON text, or null
     */
    private static function decodeJsonField($raw): array
    {
        if ($raw === null || $raw === '') return [];
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }
}
